<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('crossmatch.view');

$validityHours = max(1, (int)setting('crossmatch_validity_hours', 72));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_crossmatch') {
        require_perm('crossmatch.create');
        $reqId = (int)($_POST['request_id'] ?? 0);
        $unitId = (int)($_POST['blood_unit_id'] ?? 0);
        $method = trim((string)($_POST['test_method'] ?? 'Saline + IAT Gel Card'));
        $result = trim((string)($_POST['result'] ?? 'Pending'));
        $remarks = trim((string)($_POST['remarks'] ?? ''));

        $req = db_fetch_one("SELECT br.*, p.blood_group AS pat_bg FROM blood_requests br INNER JOIN patients p ON p.id = br.patient_id WHERE br.id = ? AND br.is_deleted = 0", [$reqId], 'i');
        $unit = db_fetch_one("SELECT * FROM blood_units WHERE id = ? AND is_deleted = 0", [$unitId], 'i');

        if (!$req || !$unit) {
            set_flash('danger', 'Invalid blood request or blood unit.');
            redirect('pages/crossmatch.php');
        }
        if ($unit['testing_status'] !== 'Approved' || $unit['group_status'] !== 'Confirmed' || $unit['is_quarantined'] || $unit['excursion_flag'] || $unit['expiry_date'] < date('Y-m-d')) {
            set_flash('danger', 'Cannot cross-match unit: unit must be lab-approved, confirmed group, non-quarantined, and non-expired.');
            redirect('pages/crossmatch.php?request_id=' . $reqId);
        }

        $allowedRes = ['Compatible', 'Incompatible', 'Pending', 'Invalid', 'Repeat Required'];
        if (!in_array($result, $allowedRes, true)) {
            $result = 'Pending';
        }

        db_begin();
        try {
            $uid = (int)current_user()['id'];
            // Invalidate any prior cross-match for this same request+unit
            db_exec("UPDATE crossmatch_records SET is_valid = 0, invalidation_reason = 'Superseded by new cross-match' WHERE request_id = ? AND blood_unit_id = ? AND is_valid = 1", [$reqId, $unitId], 'ii');

            $xmCode = next_document_number('crossmatch');
            $validUntil = date('Y-m-d H:i:s', time() + ($validityHours * 3600));
            $canApprove = has_perm('crossmatch.approve') && in_array($result, ['Compatible', 'Incompatible'], true) && !empty($_POST['approve_now']);

            $xmId = db_insert(
                "INSERT INTO crossmatch_records (crossmatch_code, request_id, patient_id, blood_unit_id, donor_blood_group, patient_blood_group, test_method, test_datetime, valid_until, technician_id, result, reviewer_id, approved_by, approved_at, is_valid, remarks)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, 1, ?)",
                [
                    $xmCode, $reqId, (int)$req['patient_id'], $unitId,
                    ($unit['confirmed_blood_group'] ?: $unit['initial_blood_group']), $req['pat_bg'],
                    $method, $validUntil, $uid, $result,
                    ($canApprove ? $uid : null), ($canApprove ? $uid : null), ($canApprove ? date('Y-m-d H:i:s') : null),
                    $remarks
                ]
            );
            audit_log('CROSSMATCH_RECORDED', 'crossmatch', $xmId, $xmCode, null, ['request' => $req['request_code'], 'unit' => $unit['barcode'], 'result' => $result, 'approved' => $canApprove]);
            db_commit();
            set_flash($result === 'Incompatible' ? 'warning' : 'success', "Cross-match {$xmCode} recorded ({$result}).");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Cross-match error: ' . $e->getMessage());
        }
        redirect('pages/crossmatch.php?request_id=' . $reqId);
    } elseif ($action === 'approve_crossmatch') {
        require_perm('crossmatch.approve');
        $xmId = (int)($_POST['crossmatch_id'] ?? 0);
        $decision = trim((string)($_POST['result'] ?? 'Compatible'));
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        $xm = db_fetch_one("SELECT * FROM crossmatch_records WHERE id = ?", [$xmId], 'i');
        if ($xm && in_array($decision, ['Compatible', 'Incompatible', 'Invalid', 'Repeat Required'], true)) {
            $uid = (int)current_user()['id'];
            $isValid = ($decision === 'Compatible') ? 1 : 0;
            db_exec(
                "UPDATE crossmatch_records SET result=?, reviewer_id=?, approved_by=?, approved_at=NOW(), is_valid=?, remarks=COALESCE(NULLIF(?,''), remarks) WHERE id=?",
                [$decision, $uid, $uid, $isValid, $remarks, $xmId],
                'siiisi'
            );
            audit_log('CROSSMATCH_APPROVED', 'crossmatch', $xmId, $xm['crossmatch_code'], ['result' => $xm['result']], ['result' => $decision]);
            set_flash('success', "Cross-match {$xm['crossmatch_code']} finalized as {$decision}.");
        }
        redirect('pages/crossmatch.php?request_id=' . ($xm['request_id'] ?? 0));
    } elseif ($action === 'invalidate_crossmatch') {
        require_perm('crossmatch.reject');
        $xmId = (int)($_POST['crossmatch_id'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? 'Invalidated by laboratory staff'));
        $xm = db_fetch_one("SELECT * FROM crossmatch_records WHERE id = ?", [$xmId], 'i');
        if ($xm) {
            db_exec("UPDATE crossmatch_records SET is_valid = 0, invalidation_reason = ? WHERE id = ?", [$reason, $xmId], 'si');
            audit_log('CROSSMATCH_INVALIDATED', 'crossmatch', $xmId, $xm['crossmatch_code'], null, null, $reason);
            set_flash('info', "Cross-match {$xm['crossmatch_code']} invalidated.");
        }
        redirect('pages/crossmatch.php?request_id=' . ($xm['request_id'] ?? 0));
    }
}

$reqFilter = (int)($_GET['request_id'] ?? 0);
$activeRequests = db_fetch_all(
    "SELECT br.id, br.request_code, br.blood_group, br.component_id, br.units_requested, br.units_fulfilled, p.patient_code, p.full_name AS patient_name, bc.short_code
     FROM blood_requests br
     INNER JOIN patients p ON p.id = br.patient_id
     INNER JOIN blood_components bc ON bc.id = br.component_id
     WHERE br.is_deleted = 0 AND br.status IN ('Approved','Partially Fulfilled')
     ORDER BY FIELD(br.priority,'Emergency','Urgent','Routine'), br.id DESC"
);
$eligibleUnits = db_fetch_all(
    "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.expiry_date, bu.inventory_status, bu.reserved_for_request_id, bc.short_code
     FROM blood_units bu INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0 AND bu.testing_status = 'Approved' AND bu.group_status = 'Confirmed'
       AND bu.is_quarantined = 0 AND bu.excursion_flag = 0 AND bu.expiry_date >= CURDATE()
       AND bu.inventory_status IN ('Available','Reserved')
     ORDER BY bu.expiry_date ASC LIMIT 200"
);

$where = $reqFilter > 0 ? "WHERE xm.request_id = " . $reqFilter : "";
$records = db_fetch_all(
    "SELECT xm.*, br.request_code, p.patient_code, p.full_name AS patient_name, bu.barcode, bc.short_code,
            t.full_name AS tech_name, ap.full_name AS approver_name
     FROM crossmatch_records xm
     INNER JOIN blood_requests br ON br.id = xm.request_id
     INNER JOIN patients p ON p.id = xm.patient_id
     INNER JOIN blood_units bu ON bu.id = xm.blood_unit_id
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     LEFT JOIN users t ON t.id = xm.technician_id
     LEFT JOIN users ap ON ap.id = xm.approved_by
     {$where}
     ORDER BY xm.id DESC LIMIT 50"
);

$page_title = 'Patient-Unit Cross-Matching';
$page_subtitle = "Specific patient-to-unit compatibility testing (Configured validity: {$validityHours} hours)";
$breadcrumbs = [['label' => 'Hospital Operations'], ['label' => 'Cross-Matching']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="alert alert-light border small mb-3">
    <i class="bi bi-shield-check text-primary me-1"></i>
    <strong>Safety Rule:</strong> Incompatible, Pending, Invalid, Expired, or Unapproved cross-matches strictly block blood issuance. Clinical compatibility decisions remain the responsibility of qualified laboratory and medical staff.
</div>

<div class="row g-3">
    <?php if (has_perm('crossmatch.create')): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Record Cross-Match Test</h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_crossmatch">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Approved Blood Request *</label>
                    <select name="request_id" class="form-select form-select-sm" required>
                        <option value="">-- Select Request --</option>
                        <?php foreach ($activeRequests as $ar): ?>
                        <option value="<?= (int)$ar['id'] ?>" <?= (int)$ar['id'] === $reqFilter ? 'selected' : '' ?>>
                            <?= e($ar['request_code']) ?> — <?= e($ar['patient_name']) ?> (Req: <?= e($ar['blood_group']) ?> <?= e($ar['short_code']) ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Blood Unit (FEFO Ordered) *</label>
                    <input type="text" class="form-control form-control-sm mb-1" placeholder="Filter barcode..." data-filter-select="xmUnitSelect">
                    <select name="blood_unit_id" id="xmUnitSelect" class="form-select form-select-sm" required>
                        <option value="">-- Select Eligible Unit --</option>
                        <?php foreach ($eligibleUnits as $eu): ?>
                        <option value="<?= (int)$eu['id'] ?>">
                            <?= e($eu['barcode']) ?> [<?= e($eu['confirmed_blood_group']) ?> <?= e($eu['short_code']) ?>] Exp <?= format_date($eu['expiry_date']) ?> (<?= e($eu['inventory_status']) ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Test Method *</label>
                    <select name="test_method" class="form-select form-select-sm">
                        <option value="Saline + IAT Gel Card">Saline + IAT Gel Card</option>
                        <option value="Tube Method (IS + 37C + AHG)">Tube Method (IS + 37C + AHG)</option>
                        <option value="Immediate Spin">Immediate Spin</option>
                        <option value="Electronic / Policy Verified">Electronic / Policy Verified</option>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Cross-Match Result *</label>
                    <select name="result" class="form-select form-select-sm">
                        <option value="Compatible">Compatible</option>
                        <option value="Incompatible">Incompatible</option>
                        <option value="Pending">Pending</option>
                        <option value="Repeat Required">Repeat Required</option>
                        <option value="Invalid">Invalid</option>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Remarks</label>
                    <input type="text" name="remarks" class="form-control form-control-sm">
                </div>
                <?php if (has_perm('crossmatch.approve')): ?>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="approve_now" id="xmApproveNow" value="1" checked>
                    <label class="form-check-label small fw-semibold" for="xmApproveNow">Approve result immediately</label>
                </div>
                <?php endif; ?>
                <button type="submit" class="btn btn-sm btn-blood w-100">Save Cross-Match</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="col-lg-<?= has_perm('crossmatch.create') ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header">
                <span>Cross-Match Registry</span>
                <?php if ($reqFilter > 0): ?><a href="<?= e(url('pages/crossmatch.php')) ?>" class="btn btn-sm btn-outline-secondary">Show All</a><?php endif; ?>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead><tr><th>XM #</th><th>Request &amp; Patient</th><th>Unit Barcode</th><th>Result</th><th>Validity</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php if (empty($records)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No cross-match records found.</td></tr>
                    <?php else: foreach ($records as $xm):
                        $isExpired = strtotime($xm['valid_until']) < time();
                    ?>
                        <tr>
                            <td><code><?= e($xm['crossmatch_code']) ?></code><div class="text-muted"><?= format_datetime($xm['test_datetime']) ?></div></td>
                            <td>
                                <a href="<?= e(url('pages/requests.php?view=' . $xm['request_id'])) ?>" class="fw-semibold"><?= e($xm['request_code']) ?></a>
                                <div><?= e($xm['patient_name']) ?> <?= blood_group_badge($xm['patient_blood_group']) ?></div>
                            </td>
                            <td>
                                <code><?= e($xm['barcode']) ?></code> <?= blood_group_badge($xm['donor_blood_group']) ?>
                                <div class="text-muted"><?= e($xm['short_code']) ?> &bull; <?= e($xm['test_method']) ?></div>
                            </td>
                            <td>
                                <?= status_badge($xm['result']) ?>
                                <?php if (!$xm['is_valid']): ?><div class="text-danger">Invalidated</div><?php endif; ?>
                                <?php if ($xm['approver_name']): ?><div class="text-success">By <?= e($xm['approver_name']) ?></div><?php else: ?><div class="text-warning">Unapproved</div><?php endif; ?>
                            </td>
                            <td>
                                <?= format_datetime($xm['valid_until']) ?>
                                <?= $isExpired ? '<div class="text-danger fw-semibold">Expired</div>' : '' ?>
                            </td>
                            <td>
                                <?php if (!$xm['approved_by'] && has_perm('crossmatch.approve')): ?>
                                <form method="post" class="d-flex gap-1 mb-1">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="approve_crossmatch">
                                    <input type="hidden" name="crossmatch_id" value="<?= (int)$xm['id'] ?>">
                                    <select name="result" class="form-select form-select-sm">
                                        <option value="Compatible">Compatible</option>
                                        <option value="Incompatible">Incompatible</option>
                                    </select>
                                    <button type="submit" class="btn btn-sm btn-success">Approve</button>
                                </form>
                                <?php endif; ?>
                                <?php if ($xm['is_valid'] && has_perm('crossmatch.reject')): ?>
                                <form method="post">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="invalidate_crossmatch">
                                    <input type="hidden" name="crossmatch_id" value="<?= (int)$xm['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Invalidate</button>
                                </form>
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
