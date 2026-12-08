<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('issues.view');

$requireXm = (bool)setting('require_crossmatch_for_issue', true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'finalize_issue') {
        require_perm('issues.issue');
        $reqId = (int)($_POST['request_id'] ?? 0);
        $unitIds = array_unique(array_filter(array_map('intval', $_POST['unit_ids'] ?? [])));
        $receivedBy = trim((string)($_POST['received_by'] ?? ''));
        $receiverIdNo = trim((string)($_POST['receiver_id_no'] ?? ''));
        $transport = trim((string)($_POST['transport_details'] ?? 'Insulated Cold Box (2-6C)'));
        $notes = trim((string)($_POST['notes'] ?? ''));
        $subToken = $_POST['sub_token'] ?? '';

        if (!consume_submission_token('issue_confirm_' . $reqId, $subToken)) {
            set_flash('warning', 'Duplicate issue submission blocked.');
            redirect('pages/issues.php?request_id=' . $reqId);
        }

        if ($reqId <= 0 || empty($unitIds) || $receivedBy === '') {
            set_flash('danger', 'Select at least one unit and enter receiver details.');
            redirect('pages/issues.php?request_id=' . $reqId);
        }

        db_begin();
        try {
            $req = db_fetch_one(
                "SELECT br.*, bc.code AS comp_code, bc.default_price
                 FROM blood_requests br
                 INNER JOIN blood_components bc ON bc.id = br.component_id
                 WHERE br.id = ? AND br.is_deleted = 0 FOR UPDATE",
                [$reqId], 'i'
            );
            if (!$req || !in_array($req['status'], ['Approved', 'Partially Fulfilled'], true)) {
                throw new RuntimeException('Blood request must be Approved before issuing.');
            }
            $remaining = (int)$req['units_requested'] - (int)$req['units_fulfilled'];
            if (count($unitIds) > $remaining) {
                throw new RuntimeException("Cannot issue " . count($unitIds) . " units; only {$remaining} unit(s) remaining on this request.");
            }

            $uid = (int)current_user()['id'];
            $validatedUnits = [];

            foreach ($unitIds as $unitId) {
                $u = db_fetch_one(
                    "SELECT bu.*, bc.code AS comp_code, bc.default_price
                     FROM blood_units bu
                     INNER JOIN blood_components bc ON bc.id = bu.component_id
                     WHERE bu.id = ? AND bu.is_deleted = 0 FOR UPDATE",
                    [$unitId], 'i'
                );
                if (!$u) {
                    throw new RuntimeException("Unit #{$unitId} not found.");
                }
                if ($u['expiry_date'] < date('Y-m-d')) {
                    throw new RuntimeException("Blocked: Unit {$u['barcode']} is expired.");
                }
                if ($u['testing_status'] !== 'Approved' || $u['group_status'] !== 'Confirmed' || $u['is_quarantined'] || $u['excursion_flag']) {
                    throw new RuntimeException("Blocked: Unit {$u['barcode']} has not passed mandatory lab clearance or is quarantined/excursion-flagged.");
                }
                if (!in_array($u['inventory_status'], ['Available', 'Reserved'], true)) {
                    throw new RuntimeException("Blocked: Unit {$u['barcode']} status is '{$u['inventory_status']}' and cannot be issued.");
                }
                if ($u['inventory_status'] === 'Reserved' && (int)$u['reserved_for_request_id'] !== $reqId) {
                    throw new RuntimeException("Blocked: Unit {$u['barcode']} is reserved for another request.");
                }

                // Check Cross-match for red cell / whole blood or when globally enforced
                $needsXm = $requireXm && in_array($u['comp_code'], ['WB', 'PRBC'], true);
                $xm = db_fetch_one(
                    "SELECT * FROM crossmatch_records
                     WHERE request_id = ? AND patient_id = ? AND blood_unit_id = ?
                       AND result = 'Compatible' AND is_valid = 1 AND approved_by IS NOT NULL AND valid_until >= NOW()
                     ORDER BY id DESC LIMIT 1",
                    [$reqId, (int)$req['patient_id'], $unitId], 'iii'
                );
                if ($needsXm && !$xm) {
                    throw new RuntimeException("Blocked: Unit {$u['barcode']} lacks a valid, approved, non-expired Compatible cross-match for this patient.");
                }

                $resRow = db_fetch_one("SELECT id FROM blood_reservations WHERE request_id = ? AND blood_unit_id = ? AND status = 'Active' FOR UPDATE", [$reqId, $unitId], 'ii');
                $validatedUnits[] = ['unit' => $u, 'xm' => $xm, 'res' => $resRow];
            }

            $issueCode = next_document_number('issue');
            $voucherNo = next_document_number('voucher');
            $issueId = db_insert(
                "INSERT INTO blood_issues (issue_code, voucher_number, request_id, patient_id, hospital_id, issue_datetime, issued_by, received_by, receiver_id_no, transport_details, status, notes)
                 VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, 'Issued', ?)",
                [$issueCode, $voucherNo, $reqId, (int)$req['patient_id'], (int)$req['hospital_id'], $uid, $receivedBy, $receiverIdNo, $transport, $notes]
            );

            $invoiceSubtotal = 0.0;
            foreach ($validatedUnits as $vu) {
                $u = $vu['unit'];
                $xm = $vu['xm'];
                $res = $vu['res'];

                db_insert(
                    "INSERT INTO blood_issue_items (issue_id, blood_unit_id, crossmatch_id, reservation_id, component_id, blood_group, unit_barcode, quantity, expiry_date)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)",
                    [$issueId, (int)$u['id'], ($xm ? (int)$xm['id'] : null), ($res ? (int)$res['id'] : null), (int)$u['component_id'], ($u['confirmed_blood_group'] ?: $u['initial_blood_group']), $u['barcode'], $u['expiry_date']]
                );

                db_exec(
                    "UPDATE blood_units SET inventory_status = 'Issued', is_reserved = 0, reserved_for_request_id = NULL WHERE id = ?",
                    [(int)$u['id']], 'i'
                );

                if ($res) {
                    db_exec("UPDATE blood_reservations SET status = 'Fulfilled' WHERE id = ?", [(int)$res['id']], 'i');
                }

                record_inventory_movement([
                    'blood_unit_id' => (int)$u['id'],
                    'from_status' => $u['inventory_status'],
                    'to_status' => 'Issued',
                    'from_location_id' => $u['storage_location_id'],
                    'to_location_id' => null,
                    'transaction_type' => 'Issue',
                    'quantity' => 1,
                    'approved_by' => $uid,
                    'reference_type' => 'blood_issue',
                    'reference_id' => $issueId,
                    'reference_code' => $issueCode,
                    'reason' => "Issued to patient/request {$req['request_code']} (Voucher {$voucherNo})",
                ]);
                $invoiceSubtotal += (float)$u['default_price'];
            }

            $newFulfilled = (int)$req['units_fulfilled'] + count($validatedUnits);
            $newReqStatus = ($newFulfilled >= (int)$req['units_requested']) ? 'Fulfilled' : 'Partially Fulfilled';
            db_exec("UPDATE blood_requests SET units_fulfilled = ?, status = ? WHERE id = ?", [$newFulfilled, $newReqStatus, $reqId], 'isi');

            // Auto-generate draft/unpaid invoice if Finance & Billing is enabled
            if (setting('billing_enabled', true) && $invoiceSubtotal > 0) {
                $invNo = next_document_number('invoice');
                $serviceFee = (float)setting('service_charge_default', 500) * count($validatedUnits);
                $subTotalAll = $invoiceSubtotal + $serviceFee;
                $taxPct = (float)setting('tax_percentage', 0);
                $taxAmt = round($subTotalAll * ($taxPct / 100), 2);
                $totalAmt = $subTotalAll + $taxAmt;

                $invId = db_insert(
                    "INSERT INTO invoices (invoice_number, invoice_date, hospital_id, patient_id, request_id, issue_id, subtotal, discount_amount, tax_amount, total_amount, paid_amount, balance_amount, status, created_by)
                     VALUES (?, CURDATE(), ?, ?, ?, ?, ?, 0.00, ?, ?, 0.00, ?, 'Unpaid', ?)",
                    [$invNo, (int)$req['hospital_id'], (int)$req['patient_id'], $reqId, $issueId, $subTotalAll, $taxAmt, $totalAmt, $totalAmt, $uid]
                );
                foreach ($validatedUnits as $vu) {
                    $u = $vu['unit'];
                    db_insert(
                        "INSERT INTO invoice_items (invoice_id, item_type, description, blood_unit_id, component_id, quantity, unit_price, line_total)
                         VALUES (?, 'Blood Component', ?, ?, ?, 1, ?, ?)",
                        [$invId, "Blood Unit {$u['barcode']} ({$u['confirmed_blood_group']})", (int)$u['id'], (int)$u['component_id'], (float)$u['default_price'], (float)$u['default_price']]
                    );
                }
                if ($serviceFee > 0) {
                    db_insert(
                        "INSERT INTO invoice_items (invoice_id, item_type, description, quantity, unit_price, line_total)
                         VALUES (?, 'Service Charges', 'Screening & Processing Charges', ?, ?, ?)",
                        [$invId, count($validatedUnits), (float)setting('service_charge_default', 500), $serviceFee]
                    );
                }
            }

            audit_log('BLOOD_ISSUED', 'issues', $issueId, $issueCode, null, ['voucher' => $voucherNo, 'request' => $req['request_code'], 'units_count' => count($validatedUnits)]);
            db_commit();
            set_flash('success', "Blood issued successfully! Issue Reference: {$issueCode} | Voucher: {$voucherNo}");
            redirect('pages/issues.php?voucher=' . $issueId);
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', $e->getMessage());
            redirect('pages/issues.php?request_id=' . $reqId);
        }
    }
}

// Printable Blood Issue Voucher (A4 or Receipt/Thermal)
if (isset($_GET['voucher'])) {
    $issueId = (int)$_GET['voucher'];
    $printMode = ($_GET['size'] ?? 'a4') === 'thermal' ? 'thermal' : 'a4';
    $issue = db_fetch_one(
        "SELECT bi.*, br.request_code, br.priority, h.hospital_name, h.city, p.patient_code, p.full_name AS patient_name, p.mr_number, p.blood_group AS patient_bg, u.full_name AS issuer_name
         FROM blood_issues bi
         INNER JOIN blood_requests br ON br.id = bi.request_id
         INNER JOIN hospitals h ON h.id = bi.hospital_id
         INNER JOIN patients p ON p.id = bi.patient_id
         LEFT JOIN users u ON u.id = bi.issued_by
         WHERE bi.id = ?",
        [$issueId], 'i'
    );
    if (!$issue) {
        set_flash('danger', 'Issue voucher not found.');
        redirect('pages/issues.php');
    }
    $items = db_fetch_all(
        "SELECT bii.*, bc.name AS component_name, bu.collection_datetime, xm.crossmatch_code, xm.result AS xm_result
         FROM blood_issue_items bii
         INNER JOIN blood_components bc ON bc.id = bii.component_id
         INNER JOIN blood_units bu ON bu.id = bii.blood_unit_id
         LEFT JOIN crossmatch_records xm ON xm.id = bii.crossmatch_id
         WHERE bii.issue_id = ?",
        [$issueId], 'i'
    );

    $page_title = 'Blood Issue Voucher: ' . $issue['voucher_number'];
    $breadcrumbs = [['label' => 'Blood Issue', 'url' => url('pages/issues.php')], ['label' => $issue['voucher_number']]];
    $page_actions = '<a href="' . e(url('pages/issues.php?voucher=' . $issueId . '&size=a4')) . '" class="btn btn-sm btn-outline-secondary">A4 Layout</a>'
        . '<a href="' . e(url('pages/issues.php?voucher=' . $issueId . '&size=thermal')) . '" class="btn btn-sm btn-outline-secondary">80mm Thermal</a>'
        . '<button onclick="window.print()" class="btn btn-sm btn-blood"><i class="bi bi-printer me-1"></i>Print Voucher</button>';
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="bbms-card p-4 mx-auto" style="max-width: <?= $printMode === 'thermal' ? '340px' : '820px' ?>;">
        <div class="text-center border-bottom pb-3 mb-3">
            <?php $voucherLogoUrl = bbms_logo_url(); ?>
            <?php if ($voucherLogoUrl !== ''): ?>
            <div class="mb-1"><img src="<?= e($voucherLogoUrl) ?>" alt="Logo" style="max-height:52px;max-width:90px;object-fit:contain;"></div>
            <?php endif; ?>
            <h2 class="h5 fw-bold mb-0"><?= e(setting('blood_bank_name')) ?></h2>
            <div class="small text-muted"><?= e(setting('blood_bank_address')) ?> &bull; Tel: <?= e(setting('blood_bank_phone')) ?></div>
            <div class="mt-2"><span class="badge bg-dark">BLOOD ISSUE &amp; COMPATIBILITY VOUCHER</span></div>
        </div>

        <div class="row g-2 small mb-3">
            <div class="col-6"><strong>Voucher #:</strong> <?= e($issue['voucher_number']) ?></div>
            <div class="col-6"><strong>Issue ID:</strong> <?= e($issue['issue_code']) ?></div>
            <div class="col-6"><strong>Request #:</strong> <?= e($issue['request_code']) ?> (<?= e($issue['priority']) ?>)</div>
            <div class="col-6"><strong>Issued At:</strong> <?= format_datetime($issue['issue_datetime']) ?></div>
            <div class="col-6"><strong>Hospital:</strong> <?= e($issue['hospital_name']) ?></div>
            <div class="col-6"><strong>Patient:</strong> <?= e($issue['patient_name']) ?> (<?= e($issue['patient_code']) ?>)</div>
            <div class="col-6"><strong>MR Number:</strong> <?= e($issue['mr_number'] ?: '—') ?></div>
            <div class="col-6"><strong>Patient Group:</strong> <?= blood_group_badge($issue['patient_bg']) ?></div>
        </div>

        <div class="table-responsive mb-3">
            <table class="table table-bordered table-sm small mb-0">
                <thead><tr><th>Unit Barcode</th><th>Group</th><th>Component</th><th>Collected</th><th>Expiry</th><th>Cross-Match</th></tr></thead>
                <tbody>
                <?php foreach ($items as $it): ?>
                    <tr>
                        <td><code><?= e($it['unit_barcode']) ?></code><div data-barcode="<?= e($it['unit_barcode']) ?>" data-barcode-height="26"></div></td>
                        <td class="fw-bold"><?= e($it['blood_group']) ?></td>
                        <td><?= e($it['component_name']) ?></td>
                        <td><?= format_date($it['collection_datetime']) ?></td>
                        <td><?= format_date($it['expiry_date']) ?></td>
                        <td><?= $it['crossmatch_code'] ? e($it['crossmatch_code'] . ' (' . $it['xm_result'] . ')') : 'Per Policy' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="alert alert-light border small py-2 mb-3">
            <strong>Handling Instructions:</strong> <?= e(setting('voucher_handling_note')) ?>
        </div>

        <div class="row g-3 small pt-3 border-top">
            <div class="col-6">
                <div><strong>Issued By:</strong> <?= e($issue['issuer_name']) ?></div>
                <div><strong>Transport:</strong> <?= e($issue['transport_details']) ?></div>
            </div>
            <div class="col-6">
                <div><strong>Received By:</strong> <?= e($issue['received_by']) ?> <?= $issue['receiver_id_no'] ? '(' . e($issue['receiver_id_no']) . ')' : '' ?></div>
                <div class="mt-3 pt-2 border-top text-muted">Receiver Signature</div>
            </div>
        </div>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

// Confirmation Page Before Finalizing Issuance (Section 29 Critical Operation UI)
if (($_GET['step'] ?? '') === 'confirm' && !empty($_GET['request_id']) && !empty($_GET['unit_ids'])) {
    require_perm('issues.issue');
    $reqId = (int)$_GET['request_id'];
    $unitIds = array_unique(array_filter(array_map('intval', (array)$_GET['unit_ids'])));
    $req = db_fetch_one(
        "SELECT br.*, h.hospital_name, p.patient_code, p.full_name AS patient_name, p.blood_group AS pat_bg, bc.name AS comp_name
         FROM blood_requests br
         INNER JOIN hospitals h ON h.id = br.hospital_id
         INNER JOIN patients p ON p.id = br.patient_id
         INNER JOIN blood_components bc ON bc.id = br.component_id
         WHERE br.id = ? AND br.is_deleted = 0",
        [$reqId], 'i'
    );
    if (!$req || empty($unitIds)) {
        set_flash('danger', 'Invalid confirmation parameters.');
        redirect('pages/issues.php');
    }
    $ph = implode(',', array_fill(0, count($unitIds), '?'));
    $selectedUnits = db_fetch_all(
        "SELECT bu.*, bc.name AS comp_name, bc.code AS comp_code
         FROM blood_units bu INNER JOIN blood_components bc ON bc.id = bu.component_id
         WHERE bu.id IN ({$ph}) AND bu.is_deleted = 0",
        $unitIds
    );

    $page_title = 'Confirm Blood Issuance';
    $breadcrumbs = [['label' => 'Blood Issue', 'url' => url('pages/issues.php?request_id=' . $reqId)], ['label' => 'Confirm']];
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="bbms-card p-4 bbms-confirm-banner" style="max-width: 820px;">
        <h2 class="h5 fw-bold text-danger mb-2"><i class="bi bi-shield-exclamation me-2"></i>Critical Action Confirmation — Blood Issuance</h2>
        <p class="small text-muted">Verify patient identity, blood group, unit barcodes, expiry dates, and cross-match compatibility before finalizing.</p>

        <div class="row g-2 small bg-white p-3 rounded border mb-3">
            <div class="col-md-6"><strong>Request #:</strong> <?= e($req['request_code']) ?> (<?= priority_badge($req['priority']) ?>)</div>
            <div class="col-md-6"><strong>Hospital:</strong> <?= e($req['hospital_name']) ?></div>
            <div class="col-md-6"><strong>Patient:</strong> <?= e($req['patient_name']) ?> (<?= e($req['patient_code']) ?>)</div>
            <div class="col-md-6"><strong>Patient Blood Group:</strong> <?= blood_group_badge($req['pat_bg']) ?> &bull; Req Component: <?= e($req['comp_name']) ?></div>
        </div>

        <h3 class="h6 fw-bold">Selected Blood Unit(s)</h3>
        <div class="table-responsive mb-3">
            <table class="table table-sm table-bordered bg-white small mb-0">
                <thead><tr><th>Unit Barcode</th><th>Blood Group</th><th>Component</th><th>Expiry</th><th>Status</th><th>Cross-Match</th></tr></thead>
                <tbody>
                <?php foreach ($selectedUnits as $su):
                    $xm = db_fetch_one("SELECT crossmatch_code, result FROM crossmatch_records WHERE request_id=? AND patient_id=? AND blood_unit_id=? AND result='Compatible' AND is_valid=1 AND approved_by IS NOT NULL AND valid_until>=NOW() ORDER BY id DESC LIMIT 1", [$reqId, (int)$req['patient_id'], (int)$su['id']], 'iii');
                ?>
                    <tr>
                        <td><code class="fw-bold fs-6"><?= e($su['barcode']) ?></code></td>
                        <td><?= blood_group_badge($su['confirmed_blood_group']) ?></td>
                        <td><?= e($su['comp_name']) ?></td>
                        <td><?= format_date($su['expiry_date']) ?></td>
                        <td><?= status_badge($su['inventory_status']) ?></td>
                        <td><?= $xm ? '<span class="text-success fw-semibold">' . e($xm['crossmatch_code']) . ' (Compatible)</span>' : '<span class="text-warning">No Valid Approved XM</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="finalize_issue">
            <input type="hidden" name="request_id" value="<?= $reqId ?>">
            <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('issue_confirm_' . $reqId)) ?>">
            <?php foreach ($unitIds as $uidVal): ?>
            <input type="hidden" name="unit_ids[]" value="<?= (int)$uidVal ?>">
            <?php endforeach; ?>

            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">Received By (Name) *</label>
                    <input type="text" name="received_by" class="form-control form-control-sm" required placeholder="Hospital messenger / nurse">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">Receiver CNIC / Staff ID</label>
                    <input type="text" name="receiver_id_no" class="form-control form-control-sm">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">Transport / Cold Chain</label>
                    <input type="text" name="transport_details" class="form-control form-control-sm" value="Insulated Cold Box (2-6C)">
                </div>
                <div class="col-12">
                    <label class="form-label small fw-semibold">Dispatch Notes</label>
                    <input type="text" name="notes" class="form-control form-control-sm">
                </div>
            </div>
            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-blood"><i class="bi bi-check2-circle me-1"></i>Confirm &amp; Finalize Blood Issue</button>
                <a href="<?= e(url('pages/issues.php?request_id=' . $reqId)) ?>" class="btn btn-outline-secondary">Back</a>
            </div>
        </form>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

// Main Issue Workspace (Select Request -> Select FEFO Eligible Units -> Confirm Screen)
$reqId = (int)($_GET['request_id'] ?? 0);
$openRequests = db_fetch_all(
    "SELECT br.*, h.hospital_name, p.full_name AS patient_name, p.patient_code, bc.name AS comp_name, bc.short_code, bc.code AS comp_code
     FROM blood_requests br
     INNER JOIN hospitals h ON h.id = br.hospital_id
     INNER JOIN patients p ON p.id = br.patient_id
     INNER JOIN blood_components bc ON bc.id = br.component_id
     WHERE br.is_deleted = 0 AND br.status IN ('Approved','Partially Fulfilled')
     ORDER BY FIELD(br.priority,'Emergency','Urgent','Routine'), br.id DESC"
);
$selectedReq = null;
$candidateUnits = [];
if ($reqId > 0) {
    foreach ($openRequests as $or) {
        if ((int)$or['id'] === $reqId) {
            $selectedReq = $or;
            break;
        }
    }
    if ($selectedReq) {
        $compatGroups = get_compatible_donor_groups($selectedReq['blood_group']);
        $ph = implode(',', array_fill(0, count($compatGroups), '?'));
        $candidateUnits = db_fetch_all(
            "SELECT bu.*, bc.short_code, bc.code AS comp_code, sl.location_code,
                    (SELECT xm.id FROM crossmatch_records xm WHERE xm.request_id = ? AND xm.patient_id = ? AND xm.blood_unit_id = bu.id AND xm.result = 'Compatible' AND xm.is_valid = 1 AND xm.approved_by IS NOT NULL AND xm.valid_until >= NOW() ORDER BY xm.id DESC LIMIT 1) AS valid_xm_id
             FROM blood_units bu
             INNER JOIN blood_components bc ON bc.id = bu.component_id
             LEFT JOIN storage_locations sl ON sl.id = bu.storage_location_id
             WHERE bu.is_deleted = 0 AND bu.component_id = ? AND bu.confirmed_blood_group IN ({$ph})
               AND bu.testing_status = 'Approved' AND bu.group_status = 'Confirmed'
               AND bu.is_quarantined = 0 AND bu.excursion_flag = 0 AND bu.expiry_date >= CURDATE()
               AND (bu.inventory_status = 'Available' OR (bu.inventory_status = 'Reserved' AND bu.reserved_for_request_id = ?))
             ORDER BY (bu.inventory_status = 'Reserved') DESC, (bu.confirmed_blood_group = ?) DESC, bu.expiry_date ASC",
            array_merge([$reqId, (int)$selectedReq['patient_id'], (int)$selectedReq['component_id']], $compatGroups, [$reqId, $selectedReq['blood_group']])
        );
    }
}

$recentIssues = db_fetch_all(
    "SELECT bi.*, br.request_code, h.hospital_name, p.full_name AS patient_name,
            (SELECT COUNT(*) FROM blood_issue_items bii WHERE bii.issue_id = bi.id) AS unit_count
     FROM blood_issues bi
     INNER JOIN blood_requests br ON br.id = bi.request_id
     INNER JOIN hospitals h ON h.id = bi.hospital_id
     INNER JOIN patients p ON p.id = bi.patient_id
     ORDER BY bi.id DESC LIMIT 25"
);

$page_title = 'Blood Issue & Dispatch';
$page_subtitle = 'FEFO stock selection, cross-match verification, confirmation gate, and printable vouchers';
$breadcrumbs = [['label' => 'Hospital Operations'], ['label' => 'Blood Issue']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <?php if (has_perm('issues.issue')): ?>
    <div class="col-lg-6">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Issue Blood for Approved Request</h2>
            <form method="get" class="mb-3">
                <label class="form-label small fw-semibold">1. Select Approved Request</label>
                <div class="input-group input-group-sm">
                    <select name="request_id" class="form-select" onchange="this.form.submit()">
                        <option value="">-- Choose Approved Request --</option>
                        <?php foreach ($openRequests as $or): ?>
                        <option value="<?= (int)$or['id'] ?>" <?= (int)$or['id'] === $reqId ? 'selected' : '' ?>>
                            [<?= e($or['priority']) ?>] <?= e($or['request_code']) ?> — <?= e($or['patient_name']) ?> (<?= e($or['blood_group']) ?> <?= e($or['short_code']) ?>, Rem: <?= (int)$or['units_requested'] - (int)$or['units_fulfilled'] ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-outline-secondary" type="submit">Load</button>
                </div>
            </form>

            <?php if ($selectedReq):
                $rem = (int)$selectedReq['units_requested'] - (int)$selectedReq['units_fulfilled'];
                $needsXm = $requireXm && in_array($selectedReq['comp_code'], ['WB', 'PRBC'], true);
            ?>
            <div class="p-2 rounded bg-light border small mb-3">
                <strong>Patient:</strong> <?= e($selectedReq['patient_name']) ?> (<?= e($selectedReq['patient_code']) ?>) &bull;
                <strong>Req:</strong> <?= blood_group_badge($selectedReq['blood_group']) ?> <?= e($selectedReq['comp_name']) ?> &bull;
                <strong>Remaining:</strong> <?= $rem ?> unit(s)
            </div>
            <form method="get">
                <input type="hidden" name="step" value="confirm">
                <input type="hidden" name="request_id" value="<?= $reqId ?>">
                <div class="small fw-semibold mb-2">2. Select Eligible Unit(s) (Sorted by Reserved &rarr; Exact Match &rarr; FEFO Earliest Expiry)</div>
                <?php if (empty($candidateUnits)): ?>
                    <div class="alert alert-warning small">No eligible units available for this request.</div>
                <?php else: ?>
                <div class="table-responsive mb-3" style="max-height:300px;overflow-y:auto;">
                    <table class="table table-sm align-middle small mb-0">
                        <thead><tr><th>Pick</th><th>Barcode</th><th>Group</th><th>Expiry</th><th>Status / XM</th></tr></thead>
                        <tbody>
                        <?php foreach ($candidateUnits as $cu):
                            $blockedByXm = ($needsXm && empty($cu['valid_xm_id']));
                        ?>
                            <tr class="<?= $blockedByXm ? 'table-light text-muted' : '' ?>">
                                <td>
                                    <input class="form-check-input" type="checkbox" name="unit_ids[]" value="<?= (int)$cu['id'] ?>" <?= $blockedByXm ? 'disabled' : '' ?>>
                                </td>
                                <td><code><?= e($cu['barcode']) ?></code><div class="text-muted"><?= e($cu['location_code']) ?></div></td>
                                <td><?= blood_group_badge($cu['confirmed_blood_group']) ?></td>
                                <td><?= format_date($cu['expiry_date']) ?></td>
                                <td>
                                    <?= status_badge($cu['inventory_status']) ?>
                                    <?php if ($cu['valid_xm_id']): ?>
                                        <span class="badge bg-success-subtle text-success">XM OK</span>
                                    <?php elseif ($needsXm): ?>
                                        <span class="badge bg-danger-subtle text-danger">Needs XM</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <button type="submit" class="btn btn-blood w-100">Proceed to Issue Confirmation &rarr;</button>
                <?php endif; ?>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <div class="col-lg-<?= has_perm('issues.issue') ? '6' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header"><span>Recent Blood Issues &amp; Vouchers</span></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead><tr><th>Issue / Voucher</th><th>Hospital &amp; Patient</th><th>Units</th><th>Date</th><th>Voucher</th></tr></thead>
                    <tbody>
                    <?php if (empty($recentIssues)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No blood issues recorded yet.</td></tr>
                    <?php else: foreach ($recentIssues as $is): ?>
                        <tr>
                            <td><strong><?= e($is['issue_code']) ?></strong><div class="text-muted"><?= e($is['voucher_number']) ?></div></td>
                            <td><?= e($is['hospital_name']) ?><div class="text-muted"><?= e($is['patient_name']) ?> (<?= e($is['request_code']) ?>)</div></td>
                            <td><strong><?= (int)$is['unit_count'] ?></strong></td>
                            <td><?= format_datetime($is['issue_datetime']) ?></td>
                            <td><a href="<?= e(url('pages/issues.php?voucher=' . $is['id'])) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer me-1"></i>Voucher</a></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
