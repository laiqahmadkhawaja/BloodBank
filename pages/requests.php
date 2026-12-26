<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('requests.view');

$bloodGroups = get_blood_groups();
$components = db_fetch_all("SELECT * FROM blood_components WHERE is_deleted = 0 AND is_active = 1 ORDER BY id ASC");
$hospitals = db_fetch_all("SELECT id, hospital_code, hospital_name FROM hospitals WHERE is_deleted = 0 AND status = 'Active' ORDER BY hospital_name ASC");
$patients = db_fetch_all("SELECT p.id, p.patient_code, p.full_name, p.mr_number, p.blood_group, p.hospital_id, p.ward, p.consultant_name FROM patients p WHERE p.is_deleted = 0 ORDER BY p.id DESC LIMIT 200");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_request') {
        require_perm('requests.create');
        $hospSel = trim((string)($_POST['hospital_id'] ?? '0'));
        $customHospName = trim((string)($_POST['custom_hospital_name'] ?? ''));
        if ($customHospName !== '') {
            $hospId = bbms_get_or_create_custom_hospital($customHospName);
        } elseif ((int)$hospSel > 0) {
            $hospId = (int)$hospSel;
        } else {
            $hospId = bbms_get_or_create_walkin_hospital();
        }

        $patId = (int)($_POST['patient_id'] ?? 0);
        $bg = trim((string)($_POST['blood_group'] ?? ''));
        $compId = (int)($_POST['component_id'] ?? 0);
        if ($compId <= 0 && !empty($components)) {
            $compId = (int)$components[0]['id'];
        }
        $unitsReq = max(1, (int)($_POST['units_requested'] ?? 1));
        $reqDtRaw = trim((string)($_POST['required_datetime'] ?? ''));
        $reqDt = $reqDtRaw !== '' ? str_replace('T', ' ', $reqDtRaw) : date('Y-m-d H:i:s', strtotime('+1 day'));
        $priority = in_array($_POST['priority'] ?? '', ['Routine', 'Urgent', 'Emergency'], true) ? $_POST['priority'] : 'Routine';
        $doctor = trim((string)($_POST['doctor_name'] ?? '')) ?: 'Attending Physician';
        $dept = trim((string)($_POST['requesting_dept'] ?? ''));
        $indication = trim((string)($_POST['clinical_indication'] ?? ''));
        $special = trim((string)($_POST['special_requirements'] ?? ''));
        $reqBy = trim((string)($_POST['requested_by_name'] ?? current_user()['full_name']));
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        $subToken = $_POST['sub_token'] ?? '';

        if (!consume_submission_token('create_req', $subToken)) {
            set_flash('warning', 'Duplicate request submission prevented.');
            redirect('pages/requests.php?open=1');
        }
        if ($patId <= 0 && !empty($_POST['new_patient_name']) && $hospId > 0 && in_array($bg, $bloodGroups, true)) {
            $newPatName = trim((string)$_POST['new_patient_name']);
            $newPatPhone = trim((string)($_POST['new_patient_phone'] ?? ''));
            $newPatMr = trim((string)($_POST['new_patient_mr'] ?? ''));
            $newPatAge = max(0, min(120, (int)($_POST['new_patient_age'] ?? 32)));
            $newPatGender = in_array($_POST['new_patient_gender'] ?? '', ['Male', 'Female', 'Other'], true) ? $_POST['new_patient_gender'] : 'Male';
            $pCode = next_document_number('patient');
            $patId = db_insert(
                "INSERT INTO patients (patient_code, full_name, mr_number, gender, age_years, hospital_id, ward, consultant_name, blood_group, contact_phone, status, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?)",
                [$pCode, $newPatName, $newPatMr, $newPatGender, $newPatAge, $hospId, $dept, $doctor, $bg, $newPatPhone, (int)current_user()['id']]
            );
            audit_log('PATIENT_CREATED', 'patients', $patId, $pCode);
        }
        $pat = db_fetch_one("SELECT * FROM patients WHERE id = ? AND is_deleted = 0", [$patId], 'i');
        if (!$pat || $hospId <= 0 || !in_array($bg, $bloodGroups, true) || $compId <= 0) {
            set_flash('danger', 'Please enter Patient Name, Age, Gender, Blood Group, and Hospital Name.');
            redirect('pages/requests.php?action=new');
        }

        db_begin();
        try {
            $reqCode = next_document_number('request');
            $autoApprove = has_perm('requests.approve') && !empty($_POST['approve_now']);
            $approvalStatus = $autoApprove ? 'Approved' : 'Pending';
            $status = $autoApprove ? 'Approved' : 'Pending Approval';
            $uid = (int)current_user()['id'];

            $reqId = db_insert(
                "INSERT INTO blood_requests (request_code, request_datetime, hospital_id, patient_id, patient_mr, blood_group, component_id, units_requested, required_datetime, priority, doctor_name, requesting_dept, clinical_indication, special_requirements, requested_by_name, approval_status, status, approved_by, approved_at, remarks, created_by)
                 VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $reqCode, $hospId, $patId, $pat['mr_number'], $bg, $compId, $unitsReq, $reqDt,
                    $priority, $doctor, $dept, $indication, $special, $reqBy, $approvalStatus, $status,
                    ($autoApprove ? $uid : null), ($autoApprove ? date('Y-m-d H:i:s') : null), $remarks, $uid
                ]
            );
            db_insert(
                "INSERT INTO blood_request_items (request_id, component_id, blood_group, units_requested, status) VALUES (?, ?, ?, ?, ?)",
                [$reqId, $compId, $bg, $unitsReq, $status]
            );
            audit_log('BLOOD_REQUEST_CREATED', 'requests', $reqId, $reqCode, null, ['patient' => $pat['patient_code'], 'bg' => $bg, 'units' => $unitsReq, 'priority' => $priority]);
            db_commit();
            set_flash('success', "Added {$pat['full_name']} ({$reqCode}) to People Waiting for Blood. Stock is unchanged until you click Issue & Report.");
            redirect('pages/requests.php?open=1');
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Error creating request: ' . $e->getMessage());
            redirect('pages/requests.php');
        }
    } elseif ($action === 'approve_request' || $action === 'reject_request') {
        $reqId = (int)($_POST['request_id'] ?? 0);
        require_perm($action === 'approve_request' ? 'requests.approve' : 'requests.reject');
        $req = db_fetch_one("SELECT * FROM blood_requests WHERE id = ? AND is_deleted = 0", [$reqId], 'i');
        if ($req) {
            $uid = (int)current_user()['id'];
            $reason = trim((string)($_POST['reason'] ?? ''));
            if ($action === 'approve_request') {
                db_exec("UPDATE blood_requests SET approval_status='Approved', status='Approved', approved_by=?, approved_at=NOW() WHERE id=?", [$uid, $reqId], 'ii');
                audit_log('BLOOD_REQUEST_APPROVED', 'requests', $reqId, $req['request_code']);
                set_flash('success', "Request {$req['request_code']} approved.");
            } else {
                db_exec("UPDATE blood_requests SET approval_status='Rejected', status='Rejected', approved_by=?, approved_at=NOW(), rejection_reason=? WHERE id=?", [$uid, $reason, $reqId], 'isi');
                audit_log('BLOOD_REQUEST_REJECTED', 'requests', $reqId, $req['request_code'], null, null, $reason);
                set_flash('warning', "Request {$req['request_code']} rejected.");
            }
        }
        redirect('pages/requests.php?view=' . $reqId);
    } elseif ($action === 'cancel_request') {
        require_perm('requests.reject');
        $reqId = (int)($_POST['request_id'] ?? 0);
        $req = db_fetch_one("SELECT * FROM blood_requests WHERE id = ? AND is_deleted = 0", [$reqId], 'i');
        if ($req && !in_array($req['status'], ['Fulfilled', 'Cancelled'], true)) {
            db_begin();
            try {
                $uid = (int)current_user()['id'];
                // Automatically release active reservations on cancellation (Section 14 rule)
                $activeRes = db_fetch_all("SELECT * FROM blood_reservations WHERE request_id = ? AND status = 'Active' FOR UPDATE", [$reqId], 'i');
                foreach ($activeRes as $rs) {
                    $u = db_fetch_one("SELECT id, inventory_status, storage_location_id, testing_status, group_status, expiry_date, excursion_flag FROM blood_units WHERE id = ? FOR UPDATE", [(int)$rs['blood_unit_id']], 'i');
                    db_exec("UPDATE blood_reservations SET status='Cancelled', released_by=?, released_at=NOW(), release_reason='Parent request cancelled' WHERE id=?", [$uid, (int)$rs['id']], 'ii');
                    if ($u && $u['inventory_status'] === 'Reserved') {
                        $restoreStatus = ($u['testing_status'] === 'Approved' && $u['group_status'] === 'Confirmed' && $u['expiry_date'] >= date('Y-m-d') && !$u['excursion_flag']) ? 'Available' : 'Quarantine';
                        db_exec("UPDATE blood_units SET inventory_status=?, is_reserved=0, reserved_for_request_id=NULL WHERE id=?", [$restoreStatus, (int)$u['id']], 'si');
                        record_inventory_movement([
                            'blood_unit_id' => (int)$u['id'],
                            'from_status' => 'Reserved',
                            'to_status' => $restoreStatus,
                            'from_location_id' => $u['storage_location_id'],
                            'to_location_id' => $u['storage_location_id'],
                            'transaction_type' => 'Reservation release',
                            'reference_type' => 'request_cancel',
                            'reference_id' => $reqId,
                            'reference_code' => $req['request_code'],
                            'reason' => 'Request cancelled; reservation released automatically',
                        ]);
                    }
                }
                db_exec("UPDATE blood_requests SET status = 'Cancelled' WHERE id = ?", [$reqId], 'i');
                audit_log('BLOOD_REQUEST_CANCELLED', 'requests', $reqId, $req['request_code'], ['status' => $req['status']], ['status' => 'Cancelled', 'released_reservations' => count($activeRes)]);
                db_commit();
                set_flash('info', "Request {$req['request_code']} cancelled and " . count($activeRes) . " reservation(s) released.");
            } catch (Throwable $e) {
                db_rollback();
                set_flash('danger', 'Failed to cancel request.');
            }
        }
        redirect('pages/requests.php?view=' . $reqId);
    } elseif ($action === 'delete_request') {
        require_any_perm(['requests.reject', 'requests.create']);
        $reqId = (int)($_POST['request_id'] ?? 0);
        $req = db_fetch_one("SELECT * FROM blood_requests WHERE id = ? AND is_deleted = 0", [$reqId], 'i');
        if ($req) {
            db_begin();
            try {
                $activeRes = db_fetch_all("SELECT * FROM blood_reservations WHERE request_id = ? AND status = 'Active'", [$reqId], 'i');
                foreach ($activeRes as $rs) {
                    db_exec("UPDATE blood_reservations SET status='Cancelled', released_by=?, released_at=NOW(), release_reason='Parent request deleted' WHERE id=?", [$uid, (int)$rs['id']], 'ii');
                    $unit = db_fetch_one("SELECT id, inventory_status, storage_location_id FROM blood_units WHERE id = ?", [(int)$rs['blood_unit_id']], 'i');
                    if ($unit && $unit['inventory_status'] === 'Reserved') {
                        db_exec("UPDATE blood_units SET inventory_status='Available', is_reserved=0, reserved_for_request_id=NULL WHERE id=?", [(int)$unit['id']], 'i');
                    }
                }
                db_exec("UPDATE blood_requests SET is_deleted = 1, status = 'Cancelled' WHERE id = ?", [$reqId], 'i');
                audit_log('BLOOD_REQUEST_DELETED', 'requests', $reqId, (string)$req['request_code'], ['status' => $req['status']], ['is_deleted' => 1]);
                db_commit();
                set_flash('success', "Request {$req['request_code']} deleted.");
            } catch (Throwable $e) {
                db_rollback();
                set_flash('danger', 'Failed to delete request.');
            }
        }
        redirect('pages/requests.php?open=1');
    }
}

// Single Request Detail + Stock Availability Check (Section 12.2)
$viewId = (int)($_GET['view'] ?? 0);
if ($viewId > 0) {
    $req = db_fetch_one(
        "SELECT br.*, h.hospital_name, h.contact_phone, p.patient_code, p.full_name AS patient_name, p.age_years AS patient_age, p.gender AS patient_gender, p.mr_number, p.blood_group AS patient_bg, bc.name AS component_name, bc.short_code
         FROM blood_requests br
         INNER JOIN hospitals h ON h.id = br.hospital_id
         INNER JOIN patients p ON p.id = br.patient_id
         INNER JOIN blood_components bc ON bc.id = br.component_id
         WHERE br.id = ? AND br.is_deleted = 0",
        [$viewId], 'i'
    );
    if (!$req) {
        set_flash('danger', 'Blood request not found.');
        redirect('pages/requests.php');
    }

    $compatGroups = get_compatible_donor_groups($req['blood_group']);
    $placeholders = implode(',', array_fill(0, count($compatGroups), '?'));

    $exactAvail = (int)db_fetch_val(
        "SELECT COUNT(*) FROM blood_units WHERE is_deleted=0 AND component_id=? AND confirmed_blood_group=? AND inventory_status='Available' AND testing_status='Approved' AND group_status='Confirmed' AND expiry_date >= CURDATE() AND is_quarantined=0 AND excursion_flag=0",
        [(int)$req['component_id'], $req['blood_group']], 'is'
    );
    $exactResv = (int)db_fetch_val(
        "SELECT COUNT(*) FROM blood_units WHERE is_deleted=0 AND component_id=? AND confirmed_blood_group=? AND inventory_status='Reserved' AND expiry_date >= CURDATE()",
        [(int)$req['component_id'], $req['blood_group']], 'is'
    );
    $compatCandidates = db_fetch_all(
        "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.expiry_date, sl.location_code, sl.location_name
         FROM blood_units bu
         LEFT JOIN storage_locations sl ON sl.id = bu.storage_location_id
         WHERE bu.is_deleted = 0 AND bu.component_id = ? AND bu.confirmed_blood_group IN ({$placeholders})
           AND bu.inventory_status = 'Available' AND bu.testing_status = 'Approved' AND bu.group_status = 'Confirmed'
           AND bu.expiry_date >= CURDATE() AND bu.is_quarantined = 0 AND bu.excursion_flag = 0
         ORDER BY (bu.confirmed_blood_group = ?) DESC, bu.expiry_date ASC LIMIT 20",
        array_merge([(int)$req['component_id']], $compatGroups, [$req['blood_group']])
    );

    $reservations = db_fetch_all(
        "SELECT res.*, bu.barcode, bu.confirmed_blood_group, bu.expiry_date
         FROM blood_reservations res INNER JOIN blood_units bu ON bu.id = res.blood_unit_id
         WHERE res.request_id = ? ORDER BY res.id DESC",
        [$viewId], 'i'
    );
    $crossmatches = db_fetch_all(
        "SELECT xm.*, bu.barcode
         FROM crossmatch_records xm INNER JOIN blood_units bu ON bu.id = xm.blood_unit_id
         WHERE xm.request_id = ? ORDER BY xm.id DESC",
        [$viewId], 'i'
    );
    $issues = db_fetch_all("SELECT * FROM blood_issues WHERE request_id = ? ORDER BY id DESC", [$viewId], 'i');

    $remaining = max(0, (int)$req['units_requested'] - (int)$req['units_fulfilled']);

    $page_title = 'Blood Request: ' . $req['request_code'];
    $breadcrumbs = [['label' => 'Requests', 'url' => url('pages/requests.php')], ['label' => $req['request_code']]];
    $page_actions = '';
    if (in_array($req['status'], ['Submitted', 'Pending Approval', 'Approved', 'Partially Fulfilled'], true) && $remaining > 0) {
        if (has_perm('issues.issue')) {
            $page_actions .= '<a href="' . e(url('pages/quick_issue.php?request_id=' . $viewId)) . '" class="btn btn-sm btn-blood"><i class="bi bi-file-earmark-medical me-1"></i>Issue &amp; Print Report</a>';
        }
        if (!is_simple_mode()) {
            if (has_perm('crossmatch.create')) {
                $page_actions .= '<a href="' . e(url('pages/crossmatch.php?request_id=' . $viewId)) . '" class="btn btn-sm btn-outline-primary"><i class="bi bi-bezier2 me-1"></i>Cross-Match</a>';
            }
            if (has_perm('reservations.create')) {
                $page_actions .= '<a href="' . e(url('pages/reservations.php?request_id=' . $viewId)) . '" class="btn btn-sm btn-outline-info"><i class="bi bi-bookmark-check me-1"></i>Reserve Stock</a>';
            }
        }
    }
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="row g-3">
        <div class="col-lg-5">
            <div class="bbms-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold"><?= e($req['request_code']) ?></span>
                    <div><?= priority_badge($req['priority']) ?> <?= status_badge($req['status']) ?></div>
                </div>
                <dl class="row small mb-0">
                    <dt class="col-5 text-muted">Hospital</dt><dd class="col-7 fw-semibold"><?= e($req['hospital_name']) ?></dd>
                    <dt class="col-5 text-muted">Patient</dt><dd class="col-7"><a href="<?= e(url('pages/patients.php?view=' . $req['patient_id'])) ?>"><?= e($req['patient_code']) ?> — <?= e($req['patient_name']) ?></a></dd>
                    <dt class="col-5 text-muted">Age / Gender</dt><dd class="col-7"><?= $req['patient_age'] ? (int)$req['patient_age'] . ' Y' : '—' ?> / <?= e($req['patient_gender'] ?: 'Male') ?></dd>
                    <dt class="col-5 text-muted">Requested Group/Comp</dt><dd class="col-7"><?= blood_group_badge($req['blood_group']) ?> <strong><?= e($req['component_name']) ?></strong></dd>
                    <dt class="col-5 text-muted">Units (Fulfilled / Req)</dt><dd class="col-7 fw-bold"><?= (int)$req['units_fulfilled'] ?> / <?= (int)$req['units_requested'] ?> (Remaining: <?= $remaining ?>)</dd>
                    <dt class="col-5 text-muted">Required By</dt><dd class="col-7"><?= format_datetime($req['required_datetime']) ?></dd>
                    <dt class="col-5 text-muted">Doctor / Dept</dt><dd class="col-7"><?= e($req['doctor_name']) ?> (<?= e($req['requesting_dept'] ?: '—') ?>)</dd>
                    <dt class="col-5 text-muted">Indication</dt><dd class="col-7"><?= e($req['clinical_indication'] ?: '—') ?></dd>
                    <dt class="col-5 text-muted">Special Req.</dt><dd class="col-7"><?= e($req['special_requirements'] ?: 'None') ?></dd>
                </dl>

                <?php if (in_array($req['status'], ['Submitted', 'Pending Approval', 'Approved', 'Partially Fulfilled'], true) && $remaining > 0 && has_perm('issues.issue')): ?>
                <div class="mt-3">
                    <a href="<?= e(url('pages/quick_issue.php?request_id=' . $viewId)) ?>" class="btn btn-blood w-100 fw-semibold">
                        <i class="bi bi-file-earmark-medical me-1"></i>Follow Up &amp; Issue Blood (Patient Issue + Report) &rarr;
                    </a>
                </div>
                <?php endif; ?>

                <?php if (in_array($req['status'], ['Submitted', 'Pending Approval'], true) && has_any_perm(['requests.approve', 'requests.reject'])): ?>
                <hr>
                <div class="d-flex gap-2 flex-wrap">
                    <?php if (has_perm('requests.approve')): ?>
                    <form method="post" class="flex-fill">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="approve_request">
                        <input type="hidden" name="request_id" value="<?= $viewId ?>">
                        <button type="submit" class="btn btn-sm btn-success w-100">Approve Request</button>
                    </form>
                    <?php endif; ?>
                    <?php if (has_perm('requests.reject')): ?>
                    <form method="post" class="flex-fill d-flex gap-1">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="reject_request">
                        <input type="hidden" name="request_id" value="<?= $viewId ?>">
                        <input type="text" name="reason" class="form-control form-control-sm" placeholder="Reject reason" required>
                        <button type="submit" class="btn btn-sm btn-outline-danger">Reject</button>
                    </form>
                    <?php endif; ?>
                </div>
                <?php elseif (!in_array($req['status'], ['Fulfilled', 'Cancelled', 'Rejected'], true) && has_perm('requests.reject')): ?>
                <hr>
                <form method="post" onsubmit="return confirm('Cancel this request and release all active reservations?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cancel_request">
                    <input type="hidden" name="request_id" value="<?= $viewId ?>">
                    <button type="submit" class="btn btn-sm btn-outline-danger">Cancel Request &amp; Release Stock</button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-lg-7">
            <!-- Stock Availability Check (Section 12.2) -->
            <div class="bbms-card p-3 mb-3">
                <h2 class="h6 fw-bold mb-2">Stock Availability Check (FEFO Candidates)</h2>
                <div class="row g-2 mb-2 small">
                    <div class="col-4"><div class="p-2 rounded bg-light border">Exact Group Available: <strong class="text-success fs-6"><?= $exactAvail ?></strong></div></div>
                    <div class="col-4"><div class="p-2 rounded bg-light border">Exact Group Reserved: <strong class="text-info fs-6"><?= $exactResv ?></strong></div></div>
                    <div class="col-4"><div class="p-2 rounded bg-light border">Compatible Pool: <strong class="fs-6"><?= count($compatCandidates) ?></strong></div></div>
                </div>
                <?php if ($exactAvail < $remaining): ?>
                <div class="alert alert-warning small py-2 mb-2">
                    <i class="bi bi-exclamation-triangle me-1"></i><strong>Insufficient Exact Stock:</strong> Only <?= $exactAvail ?> exact <?= e($req['blood_group']) ?> unit(s) available for <?= $remaining ?> remaining unit(s). Clinical staff must verify compatible alternatives or trigger <a href="<?= e(url('pages/emergency_finder.php?blood_group=' . urlencode($req['blood_group']) . '&request_id=' . $viewId)) ?>" class="fw-bold">Emergency Donor Finder</a>.
                </div>
                <?php endif; ?>
                <div class="table-responsive" style="max-height:200px;overflow-y:auto;">
                    <table class="table table-sm small mb-0">
                        <thead><tr><th>Barcode</th><th>Group</th><th>Expiry (FEFO)</th><th>Location</th></tr></thead>
                        <tbody>
                        <?php if (empty($compatCandidates)): ?>
                            <tr><td colspan="4" class="text-muted text-center py-2">No eligible available candidates found.</td></tr>
                        <?php else: foreach ($compatCandidates as $cc): ?>
                            <tr>
                                <td><a href="<?= e(url('pages/inventory.php?view=' . $cc['id'])) ?>"><code><?= e($cc['barcode']) ?></code></a></td>
                                <td><?= blood_group_badge($cc['confirmed_blood_group']) ?></td>
                                <td><?= format_date($cc['expiry_date']) ?></td>
                                <td><?= e($cc['location_code'] . ' - ' . $cc['location_name']) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Cross-match, Reservations & Issues Summary -->
            <div class="bbms-card p-3">
                <h2 class="h6 fw-bold mb-2">Linked Cross-Matches, Reservations &amp; Issues</h2>
                <div class="small mb-2"><strong>Cross-Matches:</strong> <?= count($crossmatches) ?> &bull; <strong>Reservations:</strong> <?= count($reservations) ?> &bull; <strong>Issues:</strong> <?= count($issues) ?></div>
                <?php foreach ($crossmatches as $xm): ?>
                    <div class="small border-bottom py-1">
                        <code><?= e($xm['crossmatch_code']) ?></code> &bull; Unit <code><?= e($xm['barcode']) ?></code> &bull; <?= status_badge($xm['result']) ?>
                        <?= $xm['approved_by'] ? '<span class="text-success">(Approved)</span>' : '<span class="text-warning">(Awaiting Approval)</span>' ?>
                    </div>
                <?php endforeach; ?>
                <?php foreach ($reservations as $rs): ?>
                    <div class="small border-bottom py-1">
                        <code><?= e($rs['reservation_code']) ?></code> &bull; Unit <code><?= e($rs['barcode']) ?></code> &bull; <?= status_badge($rs['status']) ?> (Expires <?= format_datetime($rs['expires_at']) ?>)
                    </div>
                <?php endforeach; ?>
                <?php foreach ($issues as $is): ?>
                    <div class="small border-bottom py-1">
                        <a href="<?= e(url('pages/issues.php?voucher=' . $is['id'])) ?>" class="fw-bold"><?= e($is['issue_code']) ?></a> &bull; Voucher <?= e($is['voucher_number']) ?> &bull; <?= format_datetime($is['issue_datetime']) ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

if (($_GET['action'] ?? '') === 'new') {
    require_perm('requests.create');
    $prePatId = (int)($_GET['patient_id'] ?? 0);
    $page_title = 'New Waiting Blood Request';
    $page_subtitle = 'مریض ویٹنگ لسٹ — Add a patient who needs blood later (Stock stays unchanged until issued)';
    $breadcrumbs = [['label' => 'People Waiting for Blood', 'url' => url('pages/requests.php?open=1')], ['label' => 'New Request']];
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="bbms-card p-3 p-md-4" style="max-width: 780px;">
        <div class="alert alert-info py-2 px-3 small mb-3">
            <i class="bi bi-info-circle me-1"></i>Enter Patient <strong>Name</strong>, <strong>Age</strong>, <strong>Gender</strong>, <strong>Blood Group</strong> &amp; <strong>Hospital</strong>. Stock and Khata are NOT affected until you click <strong>Issue &amp; Report</strong> when the patient arrives.
        </div>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_request">
            <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('create_req')) ?>">
            <div class="row g-3">
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-semibold">Patient Full Name (مریض کا نام) *</label>
                    <input type="text" name="new_patient_name" class="form-control" placeholder="Enter patient name" required>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label small fw-semibold">Age (عمر)</label>
                    <input type="number" name="new_patient_age" class="form-control" value="32" min="0" max="120">
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label small fw-semibold">Gender (جنس)</label>
                    <select name="new_patient_gender" class="form-select" data-no-search="1">
                        <option value="Male">Male</option>
                        <option value="Female">Female</option>
                        <option value="Other">Other</option>
                    </select>
                </div>

                <div class="col-6 col-md-4">
                    <label class="form-label small fw-semibold">Blood Group Needed *</label>
                    <select name="blood_group" class="form-select" required data-no-search="1">
                        <option value="">Select Group</option>
                        <?php foreach ($bloodGroups as $bg): ?>
                        <option value="<?= e($bg) ?>"><?= e(format_blood_group($bg)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label small fw-semibold">Blood Type / Comp</label>
                    <select name="component_id" class="form-select" data-no-search="1">
                        <?php foreach ($components as $cp): ?>
                        <option value="<?= (int)$cp['id'] ?>"><?= e($cp['name']) ?> (<?= e($cp['short_code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold">Bags Qty</label>
                    <input type="number" name="units_requested" class="form-control" value="1" min="1" max="50" required>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold">Urgency</label>
                    <select name="priority" class="form-select" data-no-search="1">
                        <option value="Routine">Routine</option>
                        <option value="Urgent">Urgent</option>
                        <option value="Emergency">Emergency</option>
                    </select>
                </div>

                <div class="col-12 col-md-7">
                    <label class="form-label small fw-semibold">Hospital Name (ہسپتال کا نام)</label>
                    <select name="hospital_id" id="reqHospSelect" class="form-select mb-1">
                        <option value="0">Walk-In / Direct Counter</option>
                        <?php foreach ($hospitals as $h):
                            if ($h['hospital_name'] === 'Walk-In / Direct Patient Sale' || $h['hospital_name'] === 'Walk-In / Direct Counter') continue;
                        ?>
                        <option value="<?= (int)$h['id'] ?>"><?= e($h['hospital_name']) ?> (<?= e($h['hospital_code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                    <input type="text" name="custom_hospital_name" class="form-control form-control-sm" placeholder="Or type hospital name directly (ہسپتال کا نام لکھیں)">
                </div>
                <div class="col-6 col-md-5">
                    <label class="form-label small fw-semibold">Phone (Optional)</label>
                    <input type="text" name="new_patient_phone" class="form-control" placeholder="0300-...">
                </div>

                <div class="col-12">
                    <label class="form-label small fw-semibold">Remarks / Needed Note (Optional)</label>
                    <input type="text" name="remarks" class="form-control form-control-sm" placeholder="e.g. Patient coming tomorrow morning">
                </div>
            </div>

            <details class="mt-3 border rounded p-3 bg-light">
                <summary class="small fw-semibold text-primary" style="cursor:pointer;">Optional: Pick Existing Patient / Doctor / Required Date</summary>
                <div class="row g-2 mt-1">
                    <div class="col-md-6">
                        <label class="form-label small">Existing Patient (Overrides Name Above if Picked)</label>
                        <select name="patient_id" id="reqPatientSelect" class="form-select form-select-sm">
                            <option value="0">-- New Patient (Use Name Above) --</option>
                            <?php foreach ($patients as $p): ?>
                            <option value="<?= (int)$p['id'] ?>" <?= (int)$p['id'] === $prePatId ? 'selected' : '' ?>>
                                <?= e($p['patient_code']) ?> — <?= e($p['full_name']) ?> (<?= e($p['blood_group']) ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3"><label class="form-label small">Doctor / Attendant</label><input type="text" name="doctor_name" class="form-control form-control-sm" value="Attending Physician"></div>
                    <div class="col-md-3"><label class="form-label small">Needed Date/Time</label><input type="datetime-local" name="required_datetime" class="form-control form-control-sm" value="<?= date('Y-m-d\TH:i', strtotime('+1 day')) ?>"></div>
                    <div class="col-md-4"><label class="form-label small">New Patient MR#</label><input type="text" name="new_patient_mr" class="form-control form-control-sm"></div>
                    <div class="col-md-4"><label class="form-label small">Department / Ward</label><input type="text" name="requesting_dept" class="form-control form-control-sm" placeholder="Surgery / ICU / ER"></div>
                    <div class="col-md-4"><label class="form-label small">Clinical Indication</label><input type="text" name="clinical_indication" class="form-control form-control-sm" placeholder="Pre-op / Anemia"></div>
                </div>
            </details>

            <?php if (has_perm('requests.approve')): ?>
            <input type="hidden" name="approve_now" value="1">
            <?php endif; ?>
            <div class="mt-4 d-flex gap-2 flex-wrap">
                <button type="submit" class="btn btn-blood fw-semibold"><i class="bi bi-bookmark-plus me-1"></i>Save to Waiting List (No Stock Deducted)</button>
                <a href="<?= e(url('pages/requests.php?open=1')) ?>" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

$openOnly = !empty($_GET['open']) || (($_GET['status'] ?? '') === '__open__');
$statusFilter = $openOnly ? '__open__' : trim((string)($_GET['status'] ?? ''));
$prioFilter = trim((string)($_GET['priority'] ?? ''));
$where = ["br.is_deleted = 0"];
$params = [];
if ($openOnly) {
    $where[] = "br.status IN ('Submitted','Pending Approval','Approved','Partially Fulfilled')";
} elseif ($statusFilter !== '') {
    $where[] = "br.status = ?";
    $params[] = $statusFilter;
}
if ($prioFilter !== '') {
    $where[] = "br.priority = ?";
    $params[] = $prioFilter;
}
$whereSql = implode(' AND ', $where);
$requests = db_fetch_all(
    "SELECT br.*, h.hospital_name, p.full_name AS patient_name, p.patient_code, p.age_years, p.gender, p.contact_phone, bc.short_code
     FROM blood_requests br
     INNER JOIN hospitals h ON h.id = br.hospital_id
     INNER JOIN patients p ON p.id = br.patient_id
     INNER JOIN blood_components bc ON bc.id = br.component_id
     WHERE {$whereSql}
     ORDER BY FIELD(br.priority,'Emergency','Urgent','Routine'), br.id DESC LIMIT 60",
    $params
);

$page_title = $openOnly ? 'People Waiting for Blood (Open Requests)' : 'Blood Requests';
$page_subtitle = $openOnly
    ? 'مریضوں کی ویٹنگ لسٹ — Stock is unaffected until you click Issue & Report when the patient arrives'
    : 'Hospital and patient blood component requests, stock verification, and approvals';
$breadcrumbs = [['label' => 'Hospital Operations'], ['label' => $openOnly ? 'People Waiting for Blood' : 'Blood Requests']];
$page_actions = has_perm('requests.create') ? '<a href="' . e(url('pages/requests.php?action=new')) . '" class="btn btn-sm btn-blood"><i class="bi bi-plus-circle me-1"></i>New Request</a>' : '';
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="bbms-card p-3 mb-3">
    <form method="get" class="row g-2 align-items-end">
        <div class="col-6 col-md-3">
            <label class="form-label small fw-semibold">Priority</label>
            <select name="priority" class="form-select form-select-sm" data-no-search="1">
                <option value="">All</option>
                <?php foreach (['Emergency','Urgent','Routine'] as $pr): ?>
                <option value="<?= $pr ?>" <?= $prioFilter === $pr ? 'selected' : '' ?>><?= $pr ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small fw-semibold">Status</label>
            <select name="status" class="form-select form-select-sm" data-no-search="1">
                <option value="">All</option>
                <option value="__open__" <?= $statusFilter === '__open__' ? 'selected' : '' ?>>Open / Waiting Only</option>
                <?php foreach (['Submitted','Pending Approval','Approved','Partially Fulfilled','Fulfilled','Rejected','Cancelled'] as $st): ?>
                <option value="<?= $st ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= $st ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-md-2"><button type="submit" class="btn btn-sm btn-blood w-100">Filter</button></div>
    </form>
</div>

<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
            <thead>
                <tr>
                    <th>Patient &amp; Hospital</th>
                    <th>Blood Needed</th>
                    <th>Follow Up / Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($requests)): ?>
                <tr><td colspan="3" class="text-center text-muted py-4">No patients waiting for blood right now.</td></tr>
            <?php else: foreach ($requests as $rq):
                $isOpenReq = in_array($rq['status'], ['Submitted', 'Pending Approval', 'Approved', 'Partially Fulfilled'], true);
                $remBags = max(0, (int)$rq['units_requested'] - (int)$rq['units_fulfilled']);
            ?>
                <tr>
                    <td>
                        <div class="fw-bold text-dark"><?= e($rq['patient_name']) ?>
                            <span class="fw-normal text-muted">
                                <?= $rq['age_years'] ? '(' . (int)$rq['age_years'] . 'Y/' . substr((string)$rq['gender'], 0, 1) . ')' : '(' . e($rq['gender']) . ')' ?>
                            </span>
                        </div>
                        <div class="text-muted"><?= e($rq['hospital_name']) ?></div>
                        <div style="font-size:0.72rem;" class="text-muted">
                            <a href="<?= e(url('pages/requests.php?view=' . $rq['id'])) ?>" class="fw-semibold text-decoration-none"><?= e($rq['request_code']) ?></a>
                            &bull; <?= format_datetime($rq['request_datetime']) ?>
                            <?= $rq['remarks'] ? ' &bull; ' . e($rq['remarks']) : '' ?>
                        </div>
                    </td>
                    <td>
                        <div class="mb-1">
                            <?= blood_group_badge($rq['blood_group']) ?>
                            <span class="badge bg-light text-dark border"><?= e($rq['short_code']) ?></span>
                            <span class="fw-bold ms-1"><?= (int)$rq['units_fulfilled'] ?>/<?= (int)$rq['units_requested'] ?></span>
                        </div>
                        <div class="d-flex gap-1 flex-wrap align-items-center">
                            <?= priority_badge($rq['priority']) ?>
                            <?= $isOpenReq ? '<span class="badge bg-warning-subtle text-dark border border-warning-subtle">Waiting</span>' : status_badge($rq['status']) ?>
                        </div>
                    </td>
                    <td class="text-end text-md-start" style="width:1%;white-space:nowrap;">
                        <div class="d-flex flex-column flex-md-row gap-1 align-items-stretch align-items-md-center">
                            <?php if ($isOpenReq && $remBags > 0 && has_perm('issues.issue')): ?>
                            <a href="<?= e(url('pages/quick_issue.php?request_id=' . (int)$rq['id'])) ?>" class="btn btn-sm btn-blood py-1 px-2 fw-semibold">
                                <i class="bi bi-file-earmark-medical me-1"></i>Issue &amp; Report
                            </a>
                            <?php endif; ?>
                            <a href="<?= e(url('pages/requests.php?view=' . (int)$rq['id'])) ?>" class="btn btn-sm btn-outline-secondary py-1 px-2">Details</a>
                            <?php if ($isOpenReq && has_any_perm(['requests.reject', 'requests.create'])): ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('Delete request <?= e($rq['request_code']) ?> (<?= e($rq['patient_name']) ?>)?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete_request">
                                <input type="hidden" name="request_id" value="<?= (int)$rq['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-1 px-2" title="Delete Open Request">
                                    <i class="bi bi-trash me-1"></i>Delete
                                </button>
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

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
