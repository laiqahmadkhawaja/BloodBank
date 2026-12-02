<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('laboratory.view');

$canViewRestricted = has_perm('laboratory.view_restricted');
$storageLocations = db_fetch_all("SELECT * FROM storage_locations WHERE is_deleted = 0 AND is_active = 1 ORDER BY id ASC");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $unitId = (int)($_POST['unit_id'] ?? 0);

    $unit = db_fetch_one("SELECT * FROM blood_units WHERE id = ? AND is_deleted = 0", [$unitId], 'i');
    if (!$unit) {
        set_flash('danger', 'Blood unit not found.');
        redirect('pages/laboratory.php');
    }

    if ($action === 'save_grouping') {
        require_perm('laboratory.edit');
        $forward = trim((string)($_POST['forward_grouping'] ?? ''));
        $reverse = trim((string)($_POST['reverse_grouping'] ?? ''));
        $abo = trim((string)($_POST['abo_group'] ?? ''));
        $rh = trim((string)($_POST['rh_factor'] ?? ''));
        $confirmatory = trim((string)($_POST['confirmatory_result'] ?? ''));
        $grpStatus = trim((string)($_POST['group_status'] ?? 'Preliminary'));
        $discrepancyNotes = trim((string)($_POST['discrepancy_notes'] ?? ''));
        $remarks = trim((string)($_POST['remarks'] ?? ''));

        $allowedGrpStatuses = ['Pending', 'Preliminary', 'Confirmed', 'Discrepancy', 'Rejected'];
        if (!in_array($grpStatus, $allowedGrpStatuses, true)) {
            $grpStatus = 'Preliminary';
        }
        // Only authorized approver or lab tech with approve perm can mark Confirmed
        if ($grpStatus === 'Confirmed' && !has_perm('laboratory.approve')) {
            $grpStatus = 'Preliminary';
        }

        $confirmedBg = $abo . ($rh === 'Negative' ? '-' : '+');
        // Check discrepancy against donor's initial group if not explicitly flagged
        if ($grpStatus === 'Confirmed' && $confirmedBg !== $unit['initial_blood_group'] && $discrepancyNotes === '') {
            $grpStatus = 'Discrepancy';
            $discrepancyNotes = "Auto-flagged: Lab group ({$confirmedBg}) differs from initial donor group ({$unit['initial_blood_group']}).";
        }

        db_begin();
        try {
            $uid = (int)current_user()['id'];
            $approvedBy = ($grpStatus === 'Confirmed') ? $uid : null;
            $approvedAt = ($grpStatus === 'Confirmed') ? date('Y-m-d H:i:s') : null;

            db_insert(
                "INSERT INTO blood_group_tests (blood_unit_id, sample_id, forward_grouping, reverse_grouping, abo_group, rh_factor, confirmatory_result, discrepancy_notes, status, tested_by, tested_at, approved_by, approved_at, remarks)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?)",
                [$unitId, 'SMP-' . $unit['barcode'], $forward, $reverse, $abo, $rh, $confirmatory, $discrepancyNotes, $grpStatus, $uid, $approvedBy, $approvedAt, $remarks]
            );

            $updateBg = ($grpStatus === 'Confirmed') ? $confirmedBg : $unit['confirmed_blood_group'];
            $testingStatus = in_array($grpStatus, ['Discrepancy', 'Rejected'], true) ? 'Blocked' : $unit['testing_status'];
            $isQuarantined = in_array($grpStatus, ['Discrepancy', 'Rejected'], true) ? 1 : $unit['is_quarantined'];
            $quarReason = ($grpStatus === 'Discrepancy') ? 'Blood group discrepancy unresolved' : (($grpStatus === 'Rejected') ? 'Blood group rejected' : $unit['quarantine_reason']);

            db_exec(
                "UPDATE blood_units SET abo_group=?, rh_factor=?, confirmed_blood_group=?, group_status=?, testing_status=?, is_quarantined=?, quarantine_reason=? WHERE id=?",
                [$abo, $rh, $updateBg, $grpStatus, $testingStatus, $isQuarantined, $quarReason, $unitId],
                'sssssisi'
            );

            if ($grpStatus === 'Confirmed') {
                db_exec("UPDATE donors SET blood_group = ?, blood_group_confirmed = 1 WHERE id = ?", [$confirmedBg, (int)$unit['donor_id']], 'si');
            }

            audit_log('BLOOD_GROUP_TESTED', 'laboratory', $unitId, $unit['barcode'], ['group_status' => $unit['group_status']], ['group_status' => $grpStatus, 'confirmed_bg' => $confirmedBg]);
            db_commit();
            set_flash($grpStatus === 'Discrepancy' ? 'warning' : 'success', "Blood grouping saved ({$grpStatus}).");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Failed to save blood grouping: ' . $e->getMessage());
        }
        redirect('pages/laboratory.php?unit_id=' . $unitId);
    } elseif ($action === 'save_tti') {
        require_perm('laboratory.edit');
        $tests = $_POST['tests'] ?? [];
        $uid = (int)current_user()['id'];

        db_begin();
        try {
            $hasReactive = false;
            $hasIssue = false;
            $allNonReactive = true;

            foreach ($tests as $testId => $tData) {
                $testId = (int)$testId;
                $result = trim((string)($tData['result'] ?? 'Pending'));
                $method = trim((string)($tData['method_kit'] ?? ''));
                $remarks = trim((string)($tData['remarks'] ?? ''));
                $allowedResults = ['Pending', 'Non-Reactive', 'Reactive', 'Invalid', 'Repeat Required'];
                if (!in_array($result, $allowedResults, true)) {
                    $result = 'Pending';
                }

                db_exec(
                    "UPDATE blood_unit_tests SET result=?, method_kit=?, remarks=?, tested_by=?, tested_at=NOW() WHERE id=? AND blood_unit_id=?",
                    [$result, $method, $remarks, $uid, $testId, $unitId],
                    'sssiii'
                );

                if ($result === 'Reactive') {
                    $hasReactive = true;
                    $allNonReactive = false;
                } elseif ($result !== 'Non-Reactive') {
                    $hasIssue = true;
                    $allNonReactive = false;
                }
            }

            // Determine testing_status & lock unit if Reactive/Invalid
            if ($hasReactive) {
                db_exec(
                    "UPDATE blood_units SET testing_status='Blocked', inventory_status='Quarantine', is_quarantined=1, quarantine_reason='Reactive TTI Screening Result - Blocked from Release' WHERE id=?",
                    [$unitId], 'i'
                );
                // Also propagate block to any child components of this unit
                db_exec(
                    "UPDATE blood_units SET testing_status='Blocked', inventory_status='Quarantine', is_quarantined=1, quarantine_reason='Parent unit Reactive TTI Result' WHERE parent_unit_id=?",
                    [$unitId], 'i'
                );
                record_inventory_movement([
                    'blood_unit_id' => $unitId,
                    'from_status' => $unit['inventory_status'],
                    'to_status' => 'Quarantine',
                    'from_location_id' => $unit['storage_location_id'],
                    'to_location_id' => $unit['storage_location_id'],
                    'transaction_type' => 'Testing',
                    'reference_type' => 'lab_tti',
                    'reference_id' => $unitId,
                    'reference_code' => $unit['barcode'],
                    'reason' => 'Unit quarantined due to Reactive screening test',
                ]);
            } elseif ($hasIssue) {
                db_exec("UPDATE blood_units SET testing_status='In Progress' WHERE id=?", [$unitId], 'i');
            } elseif ($allNonReactive) {
                db_exec("UPDATE blood_units SET testing_status='In Progress' WHERE id=? AND testing_status != 'Approved'", [$unitId], 'i');
            }

            audit_log('TTI_SCREENING_UPDATED', 'laboratory', $unitId, $unit['barcode'], null, ['reactive' => $hasReactive, 'all_non_reactive' => $allNonReactive]);
            db_commit();
            set_flash($hasReactive ? 'danger' : 'success', $hasReactive ? 'REACTIVE RESULT DETECTED: Unit permanently blocked & quarantined.' : 'TTI screening results saved.');
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Failed to save screening results.');
        }
        redirect('pages/laboratory.php?unit_id=' . $unitId);
    } elseif ($action === 'approve_release') {
        require_perm('laboratory.approve');
        $targetLocId = (int)($_POST['storage_location_id'] ?? 0);
        $shelfRack = trim((string)($_POST['shelf_rack'] ?? ''));
        $subToken = $_POST['sub_token'] ?? '';

        if (!consume_submission_token('lab_approve_' . $unitId, $subToken)) {
            set_flash('warning', 'Duplicate approval prevented.');
            redirect('pages/laboratory.php?unit_id=' . $unitId);
        }

        // Strict Server-Side Release Gate (Rules 4, 5, 6, 7)
        $don = db_fetch_one("SELECT status FROM donations WHERE id = ?", [(int)$unit['donation_id']], 'i');
        $ttiRows = db_fetch_all("SELECT test_name, result, is_mandatory FROM blood_unit_tests WHERE blood_unit_id = ?", [$unitId], 'i');

        $errors = [];
        if (!$don || $don['status'] !== 'Collected') {
            $errors[] = 'Source donation collection is not completed.';
        }
        if ($unit['group_status'] !== 'Confirmed' || empty($unit['confirmed_blood_group'])) {
            $errors[] = 'Blood group must be Confirmed with no unresolved discrepancies.';
        }
        if ($unit['expiry_date'] < date('Y-m-d')) {
            $errors[] = 'Unit is already expired.';
        }
        if ($unit['excursion_flag']) {
            $errors[] = 'Unit has an unresolved temperature excursion flag.';
        }
        if (empty($ttiRows)) {
            $errors[] = 'No TTI screening test records exist for this unit.';
        }
        foreach ($ttiRows as $tr) {
            if ($tr['is_mandatory'] && $tr['result'] !== 'Non-Reactive') {
                $errors[] = "Mandatory test {$tr['test_name']} is '{$tr['result']}' (must be Non-Reactive).";
            }
        }

        if (!empty($errors)) {
            set_flash('danger', 'Release Blocked: ' . implode(' ', $errors));
            redirect('pages/laboratory.php?unit_id=' . $unitId);
        }

        $loc = db_fetch_one("SELECT location_name FROM storage_locations WHERE id = ?", [$targetLocId], 'i');
        db_begin();
        try {
            $uid = (int)current_user()['id'];
            db_exec("UPDATE blood_unit_tests SET reviewed_by = ?, reviewed_at = NOW() WHERE blood_unit_id = ?", [$uid, $unitId], 'ii');
            db_exec(
                "UPDATE blood_units SET testing_status='Approved', inventory_status='Available', is_quarantined=0, quarantine_reason=NULL, storage_location_id=?, refrigerator_name=?, shelf_rack=?, approved_by=?, approved_at=NOW() WHERE id=?",
                [$targetLocId, ($loc['location_name'] ?? ''), $shelfRack, $uid, $unitId],
                'issii'
            );

            // Also update child components that were waiting on parent testing approval
            $waitingChildren = db_fetch_all("SELECT id, inventory_status, storage_location_id FROM blood_units WHERE parent_unit_id = ? AND is_deleted = 0 AND testing_status != 'Approved'", [$unitId], 'i');
            foreach ($waitingChildren as $wc) {
                db_exec(
                    "UPDATE blood_units SET confirmed_blood_group=?, abo_group=?, rh_factor=?, group_status='Confirmed', testing_status='Approved', inventory_status='Available', is_quarantined=0, quarantine_reason=NULL, approved_by=?, approved_at=NOW() WHERE id=?",
                    [$unit['confirmed_blood_group'], $unit['abo_group'], $unit['rh_factor'], $uid, (int)$wc['id']],
                    'sssii'
                );
                record_inventory_movement([
                    'blood_unit_id' => (int)$wc['id'],
                    'from_status' => $wc['inventory_status'],
                    'to_status' => 'Available',
                    'from_location_id' => $wc['storage_location_id'],
                    'to_location_id' => $wc['storage_location_id'],
                    'transaction_type' => 'Testing',
                    'approved_by' => $uid,
                    'reference_type' => 'lab_approval',
                    'reference_id' => $unitId,
                    'reference_code' => $unit['barcode'],
                    'reason' => 'Parent unit approved; component released to Available stock',
                ]);
            }

            record_inventory_movement([
                'blood_unit_id' => $unitId,
                'from_status' => $unit['inventory_status'],
                'to_status' => 'Available',
                'from_location_id' => $unit['storage_location_id'],
                'to_location_id' => $targetLocId,
                'transaction_type' => 'Testing',
                'approved_by' => $uid,
                'reference_type' => 'lab_approval',
                'reference_id' => $unitId,
                'reference_code' => $unit['barcode'],
                'reason' => 'All mandatory tests Non-Reactive and Blood Group Confirmed; released to Available stock',
            ]);

            audit_log('LAB_TESTING_APPROVED', 'laboratory', $unitId, $unit['barcode'], ['status' => $unit['inventory_status']], ['status' => 'Available', 'location' => $loc['location_name'] ?? '']);
            db_commit();
            set_flash('success', "Unit {$unit['barcode']} approved and released to Available Inventory!");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Approval error: ' . $e->getMessage());
        }
        redirect('pages/laboratory.php?unit_id=' . $unitId);
    }
}

$unitId = (int)($_GET['unit_id'] ?? 0);
if ($unitId > 0) {
    $unit = db_fetch_one(
        "SELECT bu.*, bc.name AS component_name, dnr.donor_code, dnr.full_name AS donor_name, don.donation_code, sl.location_name
         FROM blood_units bu
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         INNER JOIN donors dnr ON dnr.id = bu.donor_id
         INNER JOIN donations don ON don.id = bu.donation_id
         LEFT JOIN storage_locations sl ON sl.id = bu.storage_location_id
         WHERE bu.id = ? AND bu.is_deleted = 0",
        [$unitId], 'i'
    );
    if (!$unit) {
        set_flash('danger', 'Blood unit not found.');
        redirect('pages/laboratory.php');
    }
    $groupHistory = db_fetch_all("SELECT bgt.*, u.full_name AS tester_name FROM blood_group_tests bgt LEFT JOIN users u ON u.id = bgt.tested_by WHERE bgt.blood_unit_id = ? ORDER BY bgt.id DESC", [$unitId], 'i');
    $ttiTests = db_fetch_all("SELECT * FROM blood_unit_tests WHERE blood_unit_id = ? ORDER BY id ASC", [$unitId], 'i');
    $latestGrp = $groupHistory[0] ?? null;

    $allNonReactive = !empty($ttiTests);
    foreach ($ttiTests as $t) {
        if ($t['is_mandatory'] && $t['result'] !== 'Non-Reactive') {
            $allNonReactive = false;
        }
    }
    $readyForRelease = ($unit['group_status'] === 'Confirmed' && $allNonReactive && $unit['testing_status'] !== 'Approved' && !$unit['excursion_flag']);

    $page_title = 'Laboratory Testing: ' . $unit['barcode'];
    $breadcrumbs = [['label' => 'Laboratory', 'url' => url('pages/laboratory.php')], ['label' => $unit['barcode']]];
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="bbms-card p-3 mb-3">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <span class="text-muted small">Unit Barcode:</span> <code class="fs-5 fw-bold"><?= e($unit['barcode']) ?></code>
                <span class="ms-2"><?= blood_group_badge($unit['confirmed_blood_group'] ?: $unit['initial_blood_group']) ?></span>
                <span class="ms-1"><?= status_badge($unit['group_status']) ?></span>
                <span class="ms-1"><?= status_badge($unit['testing_status']) ?></span>
                <span class="ms-1"><?= status_badge($unit['inventory_status']) ?></span>
            </div>
            <div class="small text-muted">
                Donation: <strong><?= e($unit['donation_code']) ?></strong> &bull; Component: <strong><?= e($unit['component_name']) ?></strong> &bull; Collected: <?= format_datetime($unit['collection_datetime']) ?>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <!-- Blood Group Testing -->
        <div class="col-lg-5">
            <div class="bbms-card p-3 mb-3">
                <h2 class="h6 fw-bold mb-3">1. Blood Group Confirmation</h2>
                <?php if ($unit['group_status'] === 'Discrepancy'): ?>
                    <div class="alert alert-danger small py-2"><i class="bi bi-exclamation-octagon me-1"></i><strong>Blood Group Discrepancy:</strong> Release is blocked until resolved and confirmed by authorized staff.</div>
                <?php endif; ?>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_grouping">
                    <input type="hidden" name="unit_id" value="<?= $unitId ?>">
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Forward Grouping</label>
                            <input type="text" name="forward_grouping" class="form-control form-control-sm" value="<?= e($latestGrp['forward_grouping'] ?? 'Anti-A / Anti-B / Anti-D') ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Reverse Grouping</label>
                            <input type="text" name="reverse_grouping" class="form-control form-control-sm" value="<?= e($latestGrp['reverse_grouping'] ?? 'A1 Cells / B Cells') ?>">
                        </div>
                        <div class="col-4">
                            <label class="form-label small fw-semibold">ABO *</label>
                            <select name="abo_group" class="form-select form-select-sm" required>
                                <?php $curAbo = $latestGrp['abo_group'] ?? preg_replace('/[+-]/', '', $unit['initial_blood_group']); ?>
                                <?php foreach (['A', 'B', 'AB', 'O'] as $a): ?>
                                <option value="<?= $a ?>" <?= $curAbo === $a ? 'selected' : '' ?>><?= $a ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-4">
                            <label class="form-label small fw-semibold">Rh(D) *</label>
                            <select name="rh_factor" class="form-select form-select-sm" required>
                                <?php $curRh = $latestGrp['rh_factor'] ?? (str_ends_with($unit['initial_blood_group'], '-') ? 'Negative' : 'Positive'); ?>
                                <option value="Positive" <?= $curRh === 'Positive' ? 'selected' : '' ?>>Positive (+)</option>
                                <option value="Negative" <?= $curRh === 'Negative' ? 'selected' : '' ?>>Negative (-)</option>
                            </select>
                        </div>
                        <div class="col-4">
                            <label class="form-label small fw-semibold">Status *</label>
                            <select name="group_status" class="form-select form-select-sm">
                                <?php foreach (['Preliminary', 'Confirmed', 'Discrepancy', 'Rejected'] as $gs): ?>
                                    <?php if ($gs === 'Confirmed' && !has_perm('laboratory.approve')) continue; ?>
                                    <option value="<?= $gs ?>" <?= ($latestGrp['status'] ?? '') === $gs ? 'selected' : '' ?>><?= $gs ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Confirmatory / Discrepancy Notes</label>
                        <input type="text" name="discrepancy_notes" class="form-control form-control-sm" value="<?= e($latestGrp['discrepancy_notes'] ?? '') ?>" placeholder="Required if resolving a discrepancy">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Remarks</label>
                        <input type="text" name="remarks" class="form-control form-control-sm" value="<?= e($latestGrp['remarks'] ?? '') ?>">
                    </div>
                    <?php if (has_perm('laboratory.edit') && $unit['inventory_status'] !== 'Issued'): ?>
                    <button type="submit" class="btn btn-sm btn-outline-primary w-100">Save Blood Grouping</button>
                    <?php endif; ?>
                </form>

                <?php if (!empty($groupHistory)): ?>
                <hr>
                <div class="small fw-semibold mb-1">Grouping History</div>
                <?php foreach ($groupHistory as $gh): ?>
                    <div class="small border-bottom py-1">
                        <?= status_badge($gh['status']) ?> <strong><?= e($gh['abo_group'] . ($gh['rh_factor'] === 'Negative' ? '-' : '+')) ?></strong>
                        by <?= e($gh['tester_name'] ?: 'System') ?> &bull; <?= format_datetime($gh['tested_at']) ?>
                    </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Mandatory TTI Screening & Approval -->
        <div class="col-lg-7">
            <div class="bbms-card p-3 mb-3">
                <h2 class="h6 fw-bold mb-3">2. Mandatory Transfusion-Transmissible Infection (TTI) Panel</h2>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_tti">
                    <input type="hidden" name="unit_id" value="<?= $unitId ?>">
                    <div class="table-responsive">
                        <table class="table table-sm align-middle small">
                            <thead><tr><th>Screening Test</th><th>Method / Kit</th><th>Result</th><th>Remarks</th></tr></thead>
                            <tbody>
                            <?php foreach ($ttiTests as $t):
                                $masked = ($t['result'] === 'Reactive' && !$canViewRestricted);
                            ?>
                                <tr>
                                    <td class="fw-semibold"><?= e($t['test_name']) ?> <?= $t['is_mandatory'] ? '<span class="text-danger">*</span>' : '' ?></td>
                                    <td><input type="text" name="tests[<?= (int)$t['id'] ?>][method_kit]" class="form-control form-control-sm" value="<?= e($t['method_kit']) ?>"></td>
                                    <td>
                                        <?php if ($masked): ?>
                                            <span class="badge bg-danger">Restricted (Blocked)</span>
                                        <?php else: ?>
                                            <select name="tests[<?= (int)$t['id'] ?>][result]" class="form-select form-select-sm">
                                                <?php foreach (['Pending', 'Non-Reactive', 'Reactive', 'Invalid', 'Repeat Required'] as $resOpt): ?>
                                                <option value="<?= $resOpt ?>" <?= $t['result'] === $resOpt ? 'selected' : '' ?>><?= $resOpt ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php endif; ?>
                                    </td>
                                    <td><input type="text" name="tests[<?= (int)$t['id'] ?>][remarks]" class="form-control form-control-sm" value="<?= e($t['remarks'] ?? '') ?>"></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (has_perm('laboratory.edit') && $unit['testing_status'] !== 'Blocked' && $unit['inventory_status'] !== 'Issued'): ?>
                    <button type="submit" class="btn btn-sm btn-outline-dark">Save Screening Results</button>
                    <?php endif; ?>
                </form>
            </div>

            <!-- Testing Approval Gate -->
            <div class="bbms-card p-3 <?= $readyForRelease ? 'bbms-confirm-banner' : '' ?>">
                <h2 class="h6 fw-bold mb-2">3. Final Testing Approval &amp; Release to Available Inventory</h2>
                <?php if ($unit['testing_status'] === 'Approved'): ?>
                    <div class="alert alert-success small mb-0"><i class="bi bi-check-circle me-1"></i>Testing approved on <?= format_datetime($unit['approved_at']) ?>. Unit is cleared for inventory / component processing.</div>
                <?php elseif ($unit['testing_status'] === 'Blocked'): ?>
                    <div class="alert alert-danger small mb-0"><i class="bi bi-shield-x me-1"></i><strong>Blocked:</strong> <?= e($unit['quarantine_reason']) ?>. This unit cannot enter available stock.</div>
                <?php elseif ($readyForRelease && has_perm('laboratory.approve')): ?>
                    <p class="small text-muted mb-2">Blood group is confirmed and all mandatory TTI screening tests are Non-Reactive. Select the target refrigerator/storage location to release into Available Inventory.</p>
                    <form method="post" class="row g-2 align-items-end">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="approve_release">
                        <input type="hidden" name="unit_id" value="<?= $unitId ?>">
                        <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('lab_approve_' . $unitId)) ?>">
                        <div class="col-md-5">
                            <label class="form-label small fw-semibold">Release Storage Location *</label>
                            <select name="storage_location_id" class="form-select form-select-sm" required>
                                <?php foreach ($storageLocations as $sl): ?>
                                <option value="<?= (int)$sl['id'] ?>" <?= str_contains($sl['location_code'], 'REF-01') ? 'selected' : '' ?>><?= e($sl['location_code']) ?> — <?= e($sl['location_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Shelf / Rack</label>
                            <input type="text" name="shelf_rack" class="form-control form-control-sm" placeholder="e.g. Rack A-2">
                        </div>
                        <div class="col-md-4">
                            <button type="submit" class="btn btn-sm btn-success w-100"><i class="bi bi-check2-all me-1"></i>Approve &amp; Release Unit</button>
                        </div>
                    </form>
                <?php else: ?>
                    <div class="alert alert-warning small mb-0">
                        Unit is not yet eligible for release. Confirm blood group and complete all mandatory TTI tests as Non-Reactive first.
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

// Lab Worklist Queue
$filterStatus = trim((string)($_GET['testing_status'] ?? ''));
$where = ["bu.is_deleted = 0"];
$params = [];
if ($filterStatus !== '') {
    $where[] = "bu.testing_status = ?";
    $params[] = $filterStatus;
}
$whereSql = implode(' AND ', $where);
$units = db_fetch_all(
    "SELECT bu.*, bc.short_code, don.donation_code, dnr.donor_code
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     INNER JOIN donations don ON don.id = bu.donation_id
     INNER JOIN donors dnr ON dnr.id = bu.donor_id
     WHERE {$whereSql} AND bu.is_component = 0
     ORDER BY FIELD(bu.testing_status,'Pending','In Progress','Blocked','Approved'), bu.id DESC
     LIMIT 60",
    $params
);

$page_title = 'Laboratory Testing & Screening';
$page_subtitle = 'Blood grouping confirmation, mandatory TTI screening panel, and release authorization';
$breadcrumbs = [['label' => 'Laboratory'], ['label' => 'Screening & Grouping']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="bbms-card p-3 mb-3">
    <form method="get" class="row g-2 align-items-end">
        <div class="col-md-4">
            <label class="form-label small fw-semibold">Filter by Lab Status</label>
            <select name="testing_status" class="form-select form-select-sm">
                <option value="">All Collected Units</option>
                <?php foreach (['Pending', 'In Progress', 'Approved', 'Blocked', 'Rejected'] as $ts): ?>
                <option value="<?= $ts ?>" <?= $filterStatus === $ts ? 'selected' : '' ?>><?= $ts ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2"><button type="submit" class="btn btn-sm btn-blood">Filter</button></div>
    </form>
</div>

<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
            <thead>
                <tr>
                    <th>Unit Barcode</th>
                    <th>Donation / Donor</th>
                    <th>Initial / Confirmed Group</th>
                    <th>Group Status</th>
                    <th>TTI Screening</th>
                    <th>Inventory Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($units)): ?>
                <tr><td colspan="7" class="text-center text-muted py-4">No units queued for laboratory testing.</td></tr>
            <?php else: foreach ($units as $u): ?>
                <tr>
                    <td><a href="<?= e(url('pages/laboratory.php?unit_id=' . $u['id'])) ?>" class="fw-bold text-decoration-none"><code><?= e($u['barcode']) ?></code></a></td>
                    <td><?= e($u['donation_code']) ?><br><span class="text-muted"><?= e($u['donor_code']) ?></span></td>
                    <td><?= blood_group_badge($u['confirmed_blood_group'] ?: $u['initial_blood_group']) ?></td>
                    <td><?= status_badge($u['group_status']) ?></td>
                    <td><?= status_badge($u['testing_status']) ?></td>
                    <td><?= status_badge($u['inventory_status']) ?></td>
                    <td><a href="<?= e(url('pages/laboratory.php?unit_id=' . $u['id'])) ?>" class="btn btn-sm btn-outline-primary">Open Lab Panel</a></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
