<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('inventory.view');

$bloodGroups = get_blood_groups();
$components = db_fetch_all("SELECT * FROM blood_components WHERE is_deleted = 0 ORDER BY id ASC");
$locations = db_fetch_all("SELECT * FROM storage_locations WHERE is_deleted = 0 AND is_active = 1 ORDER BY id ASC");
$canDiscardInv = has_any_perm(['discards.create', 'inventory.adjust_stock', 'inventory.edit']);
$canVerifyPendingInv = has_any_perm(['inventory.create', 'inventory.approve', 'laboratory.approve']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'approve_pending_unit' || $action === 'discard_pending_unit') {
        $returnQs = ltrim(trim((string)($_POST['return_qs'] ?? '')), '?');
        $redirectTo = 'pages/inventory.php' . ($returnQs !== '' ? '?' . $returnQs : '');
        if (!$canVerifyPendingInv) {
            set_flash('danger', 'You do not have permission to approve or discard pending stock.');
            redirect($redirectTo);
        }
        $pUid = (int)($_POST['unit_id'] ?? 0);
        try {
            if ($action === 'approve_pending_unit') {
                $cnt = bbms_approve_pending_purchase_units([$pUid], (int)current_user()['id']);
                set_flash('success', "Approved {$cnt} Pending Stock bag into Available Stock. You can now Issue it above.");
            } else {
                $cnt = bbms_discard_pending_purchase_units([$pUid], (int)current_user()['id']);
                set_flash('warning', "Discarded {$cnt} Pending Stock bag.");
            }
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect($redirectTo);
    }

    if ($action === 'discard_bulk') {
        require_any_perm(['discards.create', 'inventory.adjust_stock', 'inventory.edit']);
        $subToken = $_POST['sub_token'] ?? '';
        $returnQs = ltrim(trim((string)($_POST['return_qs'] ?? '')), '?');
        $redirectTo = 'pages/inventory.php' . ($returnQs !== '' ? '?' . $returnQs : '');
        if (!consume_submission_token('inv_discard_bulk', $subToken)) {
            set_flash('warning', 'Duplicate discard submission blocked.');
            redirect($redirectTo);
        }
        $rawIds = explode(',', (string)($_POST['discard_unit_ids'] ?? ''));
        $reasonCat = trim((string)($_POST['reason_category'] ?? 'Expired'));
        $reasonDet = trim((string)($_POST['reason_details'] ?? ''));
        try {
            $cnt = bbms_discard_inventory_units($rawIds, $reasonCat, $reasonDet, (int)current_user()['id']);
            set_flash('success', "Discarded {$cnt} blood bag(s) from Available Stock (no issue/bill/khata entry created).");
        } catch (Throwable $e) {
            set_flash('danger', 'Discard failed: ' . $e->getMessage());
        }
        redirect($redirectTo);
    }

    $unitId = (int)($_POST['unit_id'] ?? 0);
    $unit = db_fetch_one("SELECT * FROM blood_units WHERE id = ? AND is_deleted = 0", [$unitId], 'i');

    if (!$unit) {
        set_flash('danger', 'Blood unit not found.');
        redirect('pages/inventory.php');
    }

    if ($action === 'update_expiry_date') {
        require_any_perm(['inventory.edit', 'inventory.adjust_stock']);
        $returnQs = ltrim(trim((string)($_POST['return_qs'] ?? '')), '?');
        $redirectTo = $returnQs !== '' ? ('pages/inventory.php?' . $returnQs) : ('pages/inventory.php?view=' . $unitId);
        $rawExp = trim((string)($_POST['new_expiry_date'] ?? ''));
        $newExpDate = $rawExp !== '' ? (bbms_parse_date($rawExp) ?? '') : '';
        $reason = trim((string)($_POST['reason'] ?? '')) ?: 'Expiry date updated / reversed';

        if (in_array($unit['inventory_status'], ['Issued', 'Transferred'], true)) {
            set_flash('danger', "Cannot update expiry date for unit {$unit['barcode']} (Status: {$unit['inventory_status']}).");
            redirect($redirectTo);
        }
        if ($newExpDate === '') {
            set_flash('danger', 'Please enter a valid Expiry Date (DD/MM/YYYY).');
            redirect($redirectTo);
        }

        db_begin();
        try {
            $oldExp = (string)$unit['expiry_date'];
            $curStatus = (string)$unit['inventory_status'];
            $newStatus = $curStatus;
            $todayYmd = date('Y-m-d');
            if ($newExpDate >= $todayYmd && in_array($curStatus, ['Expired', 'Discarded'], true)) {
                $newStatus = ($unit['testing_status'] === 'Approved' && $unit['group_status'] === 'Confirmed') ? 'Available' : 'Quarantine';
            }
            db_exec(
                "UPDATE blood_units SET expiry_date = ?, inventory_status = ?, is_quarantined = ? WHERE id = ?",
                [$newExpDate, $newStatus, ($newStatus === 'Quarantine' ? 1 : 0), $unitId],
                'ssii'
            );
            record_inventory_movement([
                'blood_unit_id' => $unitId,
                'from_status' => $curStatus,
                'to_status' => $newStatus,
                'from_location_id' => $unit['storage_location_id'],
                'to_location_id' => $unit['storage_location_id'],
                'transaction_type' => 'Authorized correction',
                'approved_by' => (int)current_user()['id'],
                'reference_type' => 'expiry_update',
                'reference_id' => $unitId,
                'reference_code' => $unit['barcode'],
                'reason' => "Expiry changed ({$oldExp} -> {$newExpDate}): {$reason}",
            ]);
            audit_log(
                'INVENTORY_EXPIRY_UPDATED',
                'inventory',
                $unitId,
                $unit['barcode'],
                ['expiry_date' => $oldExp, 'status' => $curStatus],
                ['expiry_date' => $newExpDate, 'status' => $newStatus],
                $reason
            );
            db_commit();
            $dispBagMsg = bbms_display_bag_no($unit['barcode']) ?: $unit['barcode'];
            set_flash('success', "Bag {$dispBagMsg} expiry updated to " . format_date($newExpDate) . ($newStatus === 'Available' ? ' — restored to Available Stock.' : '.'));
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Failed to update expiry date: ' . $e->getMessage());
        }
        redirect($redirectTo);
    }

    if ($action === 'transfer_storage') {
        require_perm('inventory.edit');
        $newLocId = (int)($_POST['storage_location_id'] ?? 0);
        $shelfRack = trim((string)($_POST['shelf_rack'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? 'Routine storage transfer'));
        $loc = db_fetch_one("SELECT location_name FROM storage_locations WHERE id = ? AND is_deleted = 0", [$newLocId], 'i');
        if (!$loc) {
            set_flash('danger', 'Invalid target storage location.');
            redirect('pages/inventory.php?view=' . $unitId);
        }

        db_begin();
        try {
            db_exec(
                "UPDATE blood_units SET storage_location_id = ?, refrigerator_name = ?, shelf_rack = ? WHERE id = ?",
                [$newLocId, $loc['location_name'], $shelfRack, $unitId],
                'issi'
            );
            record_inventory_movement([
                'blood_unit_id' => $unitId,
                'from_status' => $unit['inventory_status'],
                'to_status' => $unit['inventory_status'],
                'from_location_id' => $unit['storage_location_id'],
                'to_location_id' => $newLocId,
                'transaction_type' => 'Storage transfer',
                'reference_type' => 'storage_transfer',
                'reference_id' => $unitId,
                'reference_code' => $unit['barcode'],
                'reason' => $reason . ($shelfRack ? " (Rack: {$shelfRack})" : ''),
            ]);
            audit_log('INVENTORY_STORAGE_TRANSFER', 'inventory', $unitId, $unit['barcode'], ['location_id' => $unit['storage_location_id']], ['location_id' => $newLocId, 'shelf_rack' => $shelfRack], $reason);
            db_commit();
            set_flash('success', "Unit {$unit['barcode']} transferred to {$loc['location_name']}.");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Transfer failed: ' . $e->getMessage());
        }
        redirect('pages/inventory.php?view=' . $unitId);
    } elseif ($action === 'adjust_status') {
        require_perm('inventory.adjust_stock');
        $targetStatus = trim((string)($_POST['target_status'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));
        $subToken = $_POST['sub_token'] ?? '';

        if (!consume_submission_token('adj_' . $unitId, $subToken)) {
            set_flash('warning', 'Duplicate adjustment submission prevented.');
            redirect('pages/inventory.php?view=' . $unitId);
        }
        if ($reason === '') {
            set_flash('danger', 'A mandatory reason is required for authorized stock adjustment.');
            redirect('pages/inventory.php?view=' . $unitId);
        }

        // Validate controlled status transitions (no arbitrary unsafe shortcuts)
        $allowedTransitions = [
            'Quarantine' => ['Available', 'Discard Pending'],
            'Discard Pending' => ['Quarantine'],
            'Available' => ['Quarantine', 'Discard Pending', 'Recalled'],
            'Expired' => ['Discard Pending'],
        ];
        $curStatus = $unit['inventory_status'];
        if (empty($allowedTransitions[$curStatus]) || !in_array($targetStatus, $allowedTransitions[$curStatus], true)) {
            set_flash('danger', "Invalid status transition from {$curStatus} to {$targetStatus}. Use dedicated Issue/Return/Discard workflows.");
            redirect('pages/inventory.php?view=' . $unitId);
        }
        // Cannot adjust to Available if lab testing is not Approved, expired, or excursion flagged!
        if ($targetStatus === 'Available') {
            if ($unit['testing_status'] !== 'Approved' || $unit['group_status'] !== 'Confirmed' || $unit['expiry_date'] < date('Y-m-d') || $unit['excursion_flag']) {
                set_flash('danger', 'Safety Block: Cannot mark unit Available unless lab testing is Approved, blood group is Confirmed, unit is not expired, and no excursion flag is active.');
                redirect('pages/inventory.php?view=' . $unitId);
            }
        }

        db_begin();
        try {
            $isQuar = ($targetStatus === 'Quarantine') ? 1 : 0;
            db_exec(
                "UPDATE blood_units SET inventory_status = ?, is_quarantined = ?, quarantine_reason = ? WHERE id = ?",
                [$targetStatus, $isQuar, ($isQuar ? $reason : null), $unitId],
                'sisi'
            );
            record_inventory_movement([
                'blood_unit_id' => $unitId,
                'from_status' => $curStatus,
                'to_status' => $targetStatus,
                'from_location_id' => $unit['storage_location_id'],
                'to_location_id' => $unit['storage_location_id'],
                'transaction_type' => 'Authorized correction',
                'approved_by' => (int)current_user()['id'],
                'reference_type' => 'stock_adjustment',
                'reference_id' => $unitId,
                'reference_code' => $unit['barcode'],
                'reason' => $reason,
            ]);
            audit_log('INVENTORY_ADJUSTED', 'inventory', $unitId, $unit['barcode'], ['status' => $curStatus], ['status' => $targetStatus], $reason);
            db_commit();
            set_flash('success', "Authorized stock adjustment completed ({$curStatus} -> {$targetStatus}).");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Adjustment failed.');
        }
        redirect('pages/inventory.php?view=' . $unitId);
    }
}

// Unit Full Traceability & Lifecycle Page
$viewId = (int)($_GET['view'] ?? 0);
if ($viewId > 0) {
    $unit = db_fetch_one(
        "SELECT bu.*, bc.name AS component_name, bc.short_code, dnr.donor_code, dnr.full_name AS donor_name, dnr.donor_type,
                don.donation_code, don.donation_date, sl.location_name, sl.location_code,
                pbu.barcode AS parent_barcode
         FROM blood_units bu
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         INNER JOIN donors dnr ON dnr.id = bu.donor_id
         INNER JOIN donations don ON don.id = bu.donation_id
         LEFT JOIN storage_locations sl ON sl.id = bu.storage_location_id
         LEFT JOIN blood_units pbu ON pbu.id = bu.parent_unit_id
         WHERE bu.id = ? AND bu.is_deleted = 0",
        [$viewId], 'i'
    );
    if (!$unit) {
        set_flash('danger', 'Blood unit not found.');
        redirect('pages/inventory.php');
    }
    $movements = db_fetch_all(
        "SELECT im.*, u.full_name AS actor_name, fl.location_code AS from_loc, tl.location_code AS to_loc
         FROM inventory_movements im
         LEFT JOIN users u ON u.id = im.user_id
         LEFT JOIN storage_locations fl ON fl.id = im.from_location_id
         LEFT JOIN storage_locations tl ON tl.id = im.to_location_id
         WHERE im.blood_unit_id = ?
         ORDER BY im.id DESC",
        [$viewId], 'i'
    );
    $children = db_fetch_all(
        "SELECT bu.id, bu.barcode, bc.name AS component_name, bu.volume_ml, bu.expiry_date, bu.inventory_status
         FROM blood_units bu INNER JOIN blood_components bc ON bc.id = bu.component_id
         WHERE bu.parent_unit_id = ? AND bu.is_deleted = 0",
        [$viewId], 'i'
    );

    $page_title = 'Blood Unit Traceability: ' . $unit['barcode'];
    $breadcrumbs = [['label' => 'Inventory', 'url' => url('pages/inventory.php')], ['label' => $unit['barcode']]];
    $page_actions = '<a href="' . e(url('pages/donations.php?print_label=' . $viewId)) . '" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer me-1"></i>Print Label</a>';
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="row g-3">
        <div class="col-lg-5">
            <div class="bbms-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <div>
                        <span class="text-muted small">Blood Bag Barcode</span>
                        <h2 class="h5 fw-bold mb-0"><code><?= e($unit['barcode']) ?></code></h2>
                    </div>
                    <div class="text-end">
                        <?= blood_group_badge($unit['confirmed_blood_group'] ?: $unit['initial_blood_group']) ?>
                        <div class="mt-1"><?= status_badge($unit['inventory_status']) ?></div>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-3 my-2 p-2 bg-light rounded border">
                    <div data-barcode="<?= e($unit['barcode']) ?>" data-barcode-height="36"></div>
                    <div data-qrcode="<?= e($unit['barcode']) ?>" data-qr-cell="2"></div>
                </div>
                <dl class="row small mb-0 mt-2">
                    <dt class="col-5 text-muted">Component</dt><dd class="col-7 fw-semibold"><?= e($unit['component_name']) ?> (<?= (int)$unit['volume_ml'] ?> mL)</dd>
                    <?php if (($unit['donor_type'] ?? '') === 'External Purchase'):
                        $purchExp = bbms_find_purchase_expense_for_unit($unit);
                    ?>
                    <dt class="col-5 text-muted">Supplier / Source</dt>
                    <dd class="col-7 fw-bold">
                        <a href="<?= e(url('pages/party_ledger.php?mode=party&party=' . urlencode((string)$unit['donor_name']))) ?>" class="text-decoration-none"><?= e($unit['donor_name']) ?></a>
                        <span class="badge bg-info-subtle text-info-emphasis border ms-1">Bulk Purchase</span>
                    </dd>
                    <?php if ($purchExp): ?>
                    <dt class="col-5 text-muted">Purchase Bill</dt>
                    <dd class="col-7">
                        <a href="<?= e(url('pages/purchase_bill.php?id=' . (int)$purchExp['id'])) ?>" class="fw-semibold text-decoration-none"><code><?= e($purchExp['expense_code']) ?></code></a>
                        &bull; <?= format_date($purchExp['expense_date']) ?>
                        &bull; <span class="fw-semibold"><?= format_money($purchExp['amount']) ?></span> (<?= e($purchExp['payment_method']) ?>)
                    </dd>
                    <?php endif; ?>
                    <?php else: ?>
                    <dt class="col-5 text-muted">Donor</dt><dd class="col-7"><a href="<?= e(url('pages/donors.php?view=' . $unit['donor_id'])) ?>" class="fw-semibold text-decoration-none"><?= e($unit['donor_name']) ?> (<?= e($unit['donor_code']) ?>)</a></dd>
                    <?php endif; ?>
                    <dt class="col-5 text-muted">Source Donation</dt><dd class="col-7"><a href="<?= e(url('pages/donations.php?view=' . $unit['donation_id'])) ?>"><?= e($unit['donation_code']) ?></a></dd>
                    <?php if ($unit['parent_unit_id']): ?>
                    <dt class="col-5 text-muted">Parent Unit</dt><dd class="col-7"><a href="<?= e(url('pages/inventory.php?view=' . $unit['parent_unit_id'])) ?>"><code><?= e($unit['parent_barcode']) ?></code></a></dd>
                    <?php endif; ?>
                    <dt class="col-5 text-muted">Collection Date</dt><dd class="col-7"><?= format_datetime($unit['collection_datetime']) ?></dd>
                    <dt class="col-5 text-muted">Expiry Date</dt><dd class="col-7 fw-bold <?= $unit['expiry_date'] < date('Y-m-d') ? 'text-danger' : '' ?>"><?= format_date($unit['expiry_date']) ?></dd>
                    <dt class="col-5 text-muted">Group / Lab Status</dt><dd class="col-7"><?= status_badge($unit['group_status']) ?> <?= status_badge($unit['testing_status']) ?></dd>
                    <dt class="col-5 text-muted">Storage Location</dt><dd class="col-7"><?= e($unit['location_name'] ?: '—') ?> <?= $unit['shelf_rack'] ? '(' . e($unit['shelf_rack']) . ')' : '' ?></dd>
                    <dt class="col-5 text-muted">Quarantine / Excursion</dt><dd class="col-7"><?= $unit['is_quarantined'] ? '<span class="text-danger">' . e($unit['quarantine_reason'] ?: 'Yes') . '</span>' : 'No' ?> <?= $unit['excursion_flag'] ? '<span class="badge bg-danger">Excursion Flag</span>' : '' ?></dd>
                </dl>
            </div>

            <?php if (!empty($children)): ?>
            <div class="bbms-card p-3 mb-3">
                <h3 class="h6 fw-bold mb-2">Child Component Bags</h3>
                <?php foreach ($children as $ch): ?>
                <div class="d-flex justify-content-between align-items-center border-bottom py-1 small">
                    <a href="<?= e(url('pages/inventory.php?view=' . $ch['id'])) ?>"><code><?= e($ch['barcode']) ?></code></a>
                    <span><?= e($ch['component_name']) ?> (<?= (int)$ch['volume_ml'] ?> mL)</span>
                    <?= status_badge($ch['inventory_status']) ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if (has_any_perm(['inventory.edit', 'inventory.adjust_stock']) && !in_array($unit['inventory_status'], ['Issued', 'Transferred'], true)): ?>
            <div class="bbms-card p-3 mb-3 border-primary-subtle">
                <h3 class="h6 fw-bold mb-2 text-primary"><i class="bi bi-calendar-check me-1"></i>Edit / Reverse Expiry Date</h3>
                <form method="post" class="row g-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="update_expiry_date">
                    <input type="hidden" name="unit_id" value="<?= $viewId ?>">
                    <input type="hidden" name="return_qs" value="<?= e('view=' . $viewId) ?>">
                    <div class="col-5">
                        <label class="form-label small fw-semibold mb-1">New Expiry Date *</label>
                        <input type="text" name="new_expiry_date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(format_date($unit['expiry_date'])) ?>" placeholder="DD/MM/YYYY" required>
                    </div>
                    <div class="col-7">
                        <label class="form-label small fw-semibold mb-1">Reason / Note *</label>
                        <input type="text" name="reason" class="form-control form-control-sm" placeholder="e.g. Date corrected / Reverse expiry" required>
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-sm btn-primary fw-semibold">Update Expiry &amp; Restore Stock</button>
                    </div>
                </form>
            </div>
            <?php endif; ?>

            <?php if (has_perm('inventory.edit') && !in_array($unit['inventory_status'], ['Issued', 'Discarded', 'Transferred'], true)): ?>
            <div class="bbms-card p-3 mb-3">
                <h3 class="h6 fw-bold mb-2">Storage Location Transfer</h3>
                <form method="post" class="row g-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="transfer_storage">
                    <input type="hidden" name="unit_id" value="<?= $viewId ?>">
                    <div class="col-7">
                        <select name="storage_location_id" class="form-select form-select-sm" required>
                            <?php foreach ($locations as $loc): ?>
                            <option value="<?= (int)$loc['id'] ?>" <?= (int)$loc['id'] === (int)$unit['storage_location_id'] ? 'selected' : '' ?>><?= e($loc['location_code']) ?> — <?= e($loc['location_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-5"><input type="text" name="shelf_rack" class="form-control form-control-sm" placeholder="Shelf / Rack" value="<?= e($unit['shelf_rack']) ?>"></div>
                    <div class="col-12"><input type="text" name="reason" class="form-control form-control-sm" placeholder="Transfer reason" value="Routine storage organization"></div>
                    <div class="col-12"><button type="submit" class="btn btn-sm btn-outline-primary">Move Unit</button></div>
                </form>
            </div>
            <?php endif; ?>

            <?php if (has_perm('inventory.adjust_stock') && in_array($unit['inventory_status'], ['Quarantine', 'Available', 'Discard Pending', 'Expired'], true)): ?>
            <div class="bbms-card p-3 bbms-confirm-banner">
                <h3 class="h6 fw-bold mb-2 text-danger">Authorized Stock Status Adjustment</h3>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="adjust_status">
                    <input type="hidden" name="unit_id" value="<?= $viewId ?>">
                    <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('adj_' . $viewId)) ?>">
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Target Status</label>
                        <select name="target_status" class="form-select form-select-sm">
                            <?php if ($unit['inventory_status'] === 'Available'): ?>
                                <option value="Quarantine">Place in Quarantine</option>
                                <option value="Discard Pending">Mark Discard Pending</option>
                                <option value="Recalled">Mark Recalled</option>
                            <?php elseif ($unit['inventory_status'] === 'Quarantine'): ?>
                                <option value="Available">Release to Available (Requires Approved Lab)</option>
                                <option value="Discard Pending">Mark Discard Pending</option>
                            <?php elseif ($unit['inventory_status'] === 'Expired'): ?>
                                <option value="Discard Pending">Move to Discard Pending</option>
                            <?php else: ?>
                                <option value="Quarantine">Move to Quarantine</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Mandatory Adjustment Reason *</label>
                        <input type="text" name="reason" class="form-control form-control-sm" required placeholder="Document authorized justification">
                    </div>
                    <button type="submit" class="btn btn-sm btn-danger">Confirm Authorized Adjustment</button>
                </form>
            </div>
            <?php endif; ?>
        </div>

        <div class="col-lg-7">
            <div class="bbms-card">
                <div class="bbms-card-header"><span>Complete Stock Movement Ledger (Traceability History)</span></div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 small">
                        <thead><tr><th>Movement #</th><th>Date/Time</th><th>Type</th><th>Status Flow</th><th>Location</th><th>Actor &amp; Reason</th></tr></thead>
                        <tbody>
                        <?php foreach ($movements as $mv): ?>
                            <tr>
                                <td><code><?= e($mv['movement_code']) ?></code></td>
                                <td class="text-nowrap"><?= format_datetime($mv['transaction_at']) ?></td>
                                <td><span class="badge bg-light text-dark border"><?= e($mv['transaction_type']) ?></span></td>
                                <td><?= $mv['from_status'] ? e($mv['from_status']) . ' &rarr; ' : '' ?><strong><?= e($mv['to_status']) ?></strong></td>
                                <td><?= $mv['from_loc'] ? e($mv['from_loc']) . ' &rarr; ' : '' ?><?= e($mv['to_loc'] ?: '—') ?></td>
                                <td>
                                    <div class="fw-semibold"><?= e($mv['actor_name'] ?: 'System') ?></div>
                                    <div class="text-muted"><?= e($mv['reason']) ?> <?= $mv['reference_code'] ? '[' . e($mv['reference_code']) . ']' : '' ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

// Inventory Search & FEFO Filter List
$bgFilter = trim((string)($_GET['blood_group'] ?? ''));
$compFilter = (int)($_GET['component_id'] ?? 0);
$excludeFfp = !empty($_GET['exclude_ffp']);
$statusFilter = trim((string)($_GET['status'] ?? ''));
$locFilter = (int)($_GET['location_id'] ?? 0);
$barcodeFilter = trim((string)($_GET['barcode'] ?? ''));
$expWindow = trim((string)($_GET['expiring'] ?? ''));
$rawSort = trim((string)($_GET['sort'] ?? 'collected_asc'));
$sortMode = in_array($rawSort, ['collected_asc', 'collected_desc', 'fefo', 'newest'], true) ? $rawSort : 'collected_asc';
$orderMap = [
    'collected_asc'  => "DATE(bu.collection_datetime) ASC, bu.collection_datetime ASC, bu.expiry_date ASC, bu.id ASC",
    'collected_desc' => "DATE(bu.collection_datetime) DESC, bu.collection_datetime DESC, bu.id DESC",
    'fefo'           => "bu.expiry_date ASC, bu.collection_datetime ASC, bu.id ASC",
    'newest'         => "bu.id DESC",
];
$orderSql = $orderMap[$sortMode];

$where = ["bu.is_deleted = 0"];
$params = [];
if ($bgFilter !== '') {
    $where[] = "COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) = ?";
    $params[] = $bgFilter;
}
if ($compFilter > 0) {
    $where[] = "bu.component_id = ?";
    $params[] = $compFilter;
} elseif ($excludeFfp) {
    $where[] = "bc.code != 'FFP' AND COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) != 'FFP'";
}
if ($statusFilter !== '') {
    if ($statusFilter === 'Discarded' && $expWindow === '') {
        $where[] = "(bu.inventory_status IN ('Discarded', 'Expired') OR (bu.inventory_status IN ('Available', 'Reserved') AND bu.expiry_date < CURDATE()))";
    } else {
        $where[] = "bu.inventory_status = ?";
        $params[] = $statusFilter;
    }
}
if ($locFilter > 0) {
    $where[] = "bu.storage_location_id = ?";
    $params[] = $locFilter;
}
if ($barcodeFilter !== '') {
    $where[] = "(bu.barcode LIKE ? OR dnr.donor_code LIKE ? OR don.donation_code LIKE ? OR dnr.full_name LIKE ? OR COALESCE(don.collection_location, '') LIKE ?)";
    $like = '%' . $barcodeFilter . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
if ($expWindow === 'expired') {
    $where[] = "((bu.inventory_status IN ('Available','Reserved') AND bu.expiry_date < CURDATE()) OR bu.inventory_status = 'Expired')";
} elseif ($expWindow === 'today') {
    $where[] = "bu.expiry_date = CURDATE() AND bu.inventory_status IN ('Available','Reserved')";
} elseif (ctype_digit($expWindow) && (int)$expWindow > 0) {
    $expDaysInt = min(3650, (int)$expWindow);
    $where[] = "bu.expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL {$expDaysInt} DAY) AND bu.inventory_status IN ('Available','Reserved')";
}
$whereSql = implode(' AND ', $where);

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    require_perm('inventory.export');
    $expRaw = db_fetch_all(
        "SELECT bu.barcode, COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) AS blood_group, bc.name AS component, bu.volume_ml,
                bu.collection_datetime, bu.expiry_date, dnr.full_name AS donor_name, dnr.donor_code, dnr.donor_type,
                don.donation_type, don.collection_location, bu.notes, bu.qr_data, bu.inventory_status, bu.testing_status
         FROM blood_units bu
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         INNER JOIN donors dnr ON dnr.id = bu.donor_id
         INNER JOIN donations don ON don.id = bu.donation_id
         WHERE {$whereSql} ORDER BY {$orderSql}",
        $params
    );
    $expRows = [];
    foreach ($expRaw as $er) {
        $src = bbms_describe_unit_source($er);
        $expRows[] = [
            'barcode' => $er['barcode'],
            'blood_group' => $er['blood_group'],
            'component' => $er['component'],
            'volume_ml' => $er['volume_ml'],
            'supplier_source' => $src['name'] . ' (' . $src['path'] . ')',
            'collection_datetime' => $er['collection_datetime'],
            'expiry_date' => $er['expiry_date'],
            'inventory_status' => $er['inventory_status'],
            'testing_status' => $er['testing_status'],
        ];
    }
    stream_csv('blood_inventory_' . date('Ymd') . '.csv', ['Barcode', 'Blood Group', 'Component', 'Volume (mL)', 'Supplier / Source', 'Collected', 'Expiry Date', 'Status', 'Lab Status'], $expRows, 'inventory');
}

$total = (int)db_fetch_val(
    "SELECT COUNT(*) FROM blood_units bu INNER JOIN blood_components bc ON bc.id = bu.component_id INNER JOIN donors dnr ON dnr.id = bu.donor_id INNER JOIN donations don ON don.id = bu.donation_id WHERE {$whereSql}",
    $params
);
$invPerPage = ($statusFilter === 'Available' || $statusFilter === 'Reserved' || $isExpiryView || $bgFilter !== '') ? 500 : 100;
$pg = paginate_params($total, $invPerPage);
$units = db_fetch_all(
    "SELECT bu.*, bc.short_code, bc.name AS component_name, sl.location_code, sl.location_name,
            dnr.donor_code, dnr.full_name AS donor_name, dnr.donor_type,
            don.donation_code, don.donation_type, don.collection_location
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     INNER JOIN donors dnr ON dnr.id = bu.donor_id
     INNER JOIN donations don ON don.id = bu.donation_id
     LEFT JOIN storage_locations sl ON sl.id = bu.storage_location_id
     WHERE {$whereSql}
     ORDER BY {$orderSql} LIMIT {$pg['per_page']} OFFSET {$pg['offset']}",
    $params
);

$expPast = (int)db_fetch_val("SELECT COUNT(*) FROM blood_units WHERE is_deleted=0 AND ((inventory_status IN ('Available','Reserved') AND expiry_date < CURDATE()) OR inventory_status = 'Expired')");
$exp3 = (int)db_fetch_val("SELECT COUNT(*) FROM blood_units WHERE is_deleted=0 AND inventory_status IN ('Available','Reserved') AND expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 3 DAY)");
$exp7 = (int)db_fetch_val("SELECT COUNT(*) FROM blood_units WHERE is_deleted=0 AND inventory_status IN ('Available','Reserved') AND expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)");
$exp15 = (int)db_fetch_val("SELECT COUNT(*) FROM blood_units WHERE is_deleted=0 AND inventory_status IN ('Available','Reserved') AND expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 15 DAY)");
$invPendingUnits = ($statusFilter !== 'Testing Pending' && $expWindow === '')
    ? bbms_get_pending_stock_units($bgFilter !== '' ? $bgFilter : null)
    : [];

$isExpiryView = ($expWindow !== '');
$isDiscardMode = (($_GET['discard_mode'] ?? '') === '1');
$page_title = $isDiscardMode
    ? 'Discard Stock — Available Blood Bags'
    : ($isExpiryView
        ? 'Expiry Watch (' . ($expWindow === 'expired' ? 'Already Expired' : ($expWindow === 'today' ? 'Expiring Today' : 'Within ' . $expWindow . ' Days')) . ')'
        : ($compFilter > 0 ? 'FFP / Component Stock' : ($excludeFfp ? 'Whole Blood Stock' : 'Blood Inventory Management')));
$page_subtitle = $isDiscardMode
    ? 'Select any bag below and click Discard (or select multiple bags and click Discard Selected)'
    : ($isExpiryView
        ? 'Check expired / expiring bags, reverse or fix expiry dates, or discard expired stock'
        : 'Bag-level blood and component stock with supplier/source path, FEFO sorting, and traceability ledger');
$breadcrumbs = [['label' => 'Inventory'], ['label' => $isDiscardMode ? 'Discard Stock' : ($isExpiryView ? 'Expiry Watch' : 'Blood Units')]];
$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<button type="button" id="invTopFilterToggleBtn" class="btn btn-sm btn-outline-dark fw-semibold"><i class="bi bi-sliders me-1"></i>Filters</button>'
    . '</div>';
include __DIR__ . '/../includes/layout_start.php';
?>

<?php if ($isExpiryView): ?>
<div class="alert <?= $expWindow === 'expired' ? 'alert-danger' : 'alert-warning' ?> d-flex justify-content-between align-items-center flex-wrap gap-2 small mb-3 bbms-no-print">
    <div>
        <i class="bi bi-hourglass-split me-1"></i>
        <strong>Expiry Watch:</strong>
        <span class="text-danger fw-bold"><?= $expPast ?> Expired</span> &bull;
        <?= $exp3 ?> in 3d &bull;
        <?= $exp7 ?> in 7d &bull;
        <?= $exp15 ?> in 15d
    </div>
    <div class="d-flex gap-1 flex-wrap">
        <a href="<?= e(url('pages/inventory.php?expiring=expired&sort=fefo')) ?>" class="btn btn-sm <?= $expWindow === 'expired' ? 'btn-danger fw-bold' : 'btn-outline-danger fw-semibold' ?>">Expired (<?= $expPast ?>)</a>
        <a href="<?= e(url('pages/inventory.php?expiring=3&sort=fefo')) ?>" class="btn btn-sm <?= $expWindow === '3' ? 'btn-dark' : 'btn-warning' ?>">3-Day (<?= $exp3 ?>)</a>
        <a href="<?= e(url('pages/inventory.php?expiring=7&sort=fefo')) ?>" class="btn btn-sm <?= $expWindow === '7' ? 'btn-dark' : 'btn-outline-dark' ?>">7-Day (<?= $exp7 ?>)</a>
        <a href="<?= e(url('pages/inventory.php?expiring=15&sort=fefo')) ?>" class="btn btn-sm <?= $expWindow === '15' ? 'btn-dark' : 'btn-outline-dark' ?>">15-Day (<?= $exp15 ?>)</a>
    </div>
</div>
<?php endif; ?>

<!-- Compact Search Bar (Top) -->
<div class="bbms-card p-2 px-3 mb-3 bbms-no-print">
    <form method="get" class="row g-2 align-items-center">
        <?php if ($excludeFfp): ?><input type="hidden" name="exclude_ffp" value="1"><?php endif; ?>
        <?php if ($compFilter > 0): ?><input type="hidden" name="component_id" value="<?= (int)$compFilter ?>"><?php endif; ?>
        <?php if ($expWindow !== ''): ?><input type="hidden" name="expiring" value="<?= e($expWindow) ?>"><?php endif; ?>
        <?php if ($sortMode !== 'collected_asc'): ?><input type="hidden" name="sort" value="<?= e($sortMode) ?>"><?php endif; ?>
        <div class="col-12 col-md-5">
            <input type="text" name="barcode" id="invQuickSearch" class="form-control form-control-sm" value="<?= e($barcodeFilter) ?>" placeholder="Search Bag #, Supplier or Donor...">
        </div>
        <div class="col-6 col-md-3">
            <select name="blood_group" id="invQuickBg" class="form-select form-select-sm" data-no-search="1">
                <option value="">All Blood Groups</option>
                <?php foreach ($bloodGroups as $bg): ?>
                <option value="<?= e($bg) ?>" <?= $bgFilter === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <select name="status" class="form-select form-select-sm" data-no-search="1">
                <option value="">All Statuses</option>
                <?php foreach (['Available','Reserved','Testing Pending','Quarantine','Processing','Issued','Returned Pending Inspection','Discard Pending','Discarded','Expired','Recalled','Transferred'] as $st): ?>
                <option value="<?= $st ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= $st ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-md-2 d-grid">
            <button type="submit" class="btn btn-sm btn-blood fw-semibold"><i class="bi bi-search me-1"></i>Search</button>
        </div>
    </form>
</div>

<div class="bbms-card">
    <?php $showInvCheckCol = has_perm('issues.view') || $canDiscardInv; ?>
    <?php if ($showInvCheckCol): ?>
    <div id="invBulkBar" class="d-none p-2 px-3 bg-primary-subtle border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2 small">
        <div>
            <i class="bi bi-check2-square text-primary me-1"></i>
            <strong id="invSelCount">0</strong> bag(s) selected
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <button type="button" id="invClearSelBtn" class="btn btn-sm btn-outline-secondary py-0 px-2">Clear</button>
            <?php if ($canDiscardInv): ?>
            <button type="button" id="invDiscardSelectedBtn" class="btn btn-sm btn-outline-danger fw-semibold py-0 px-3">
                <i class="bi bi-trash me-1"></i>Discard Selected (<span id="invDiscardCountBtn">0</span>)
            </button>
            <?php endif; ?>
            <?php if (!$isExpiryView && has_perm('issues.view')): ?>
            <button type="button" id="invIssueSelectedBtn" class="btn btn-sm btn-blood fw-semibold py-0 px-3">
                <i class="bi bi-droplet-half me-1"></i>Issue Selected (<span id="invSelCountBtn">0</span>)
            </button>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <style>
        .inv-grp-details { border: 1px solid #cbd5e1; border-radius: 6px; margin-bottom: 6px; background: #fff; overflow: hidden; }
        .inv-grp-details.grp-neg { border-color: #f1a7a7; }
        .inv-grp-details.grp-pos { border-color: #a3cfbb; }
        .inv-grp-details.grp-ffp { border-color: #9ec5fe; }
        .inv-grp-summary { list-style: none; cursor: pointer; padding: 7px 12px; display: flex; align-items: center; justify-content: space-between; gap: 10px; user-select: none; background: #f8fafc; }
        .inv-grp-summary::-webkit-details-marker { display: none; }
        .inv-grp-details[open] .inv-grp-summary { border-bottom: 1px solid #cbd5e1; }
        .inv-grp-details[open] .inv-grp-toggle-lbl::after { content: "Close"; }
        .inv-grp-details:not([open]) .inv-grp-toggle-lbl::after { content: "Open"; }
        .inv-grp-details[open] .inv-grp-chev { transform: rotate(180deg); }
        .inv-grp-chev { transition: transform .15s ease; display: inline-block; }
        .inv-grp-table tbody tr > td { border-bottom: 1px solid #e2e8f0 !important; }
    </style>
    <?php
    $grpOrder = ['A+','B+','O+','AB+','A-','B-','O-','AB-','FFP'];
    $groupedUnits = [];
    foreach ($units as $u) {
        $isFfpUnit = (strtoupper((string)($u['short_code'] ?? '')) === 'FFP');
        $rawBg = trim((string)($u['confirmed_blood_group'] ?: $u['initial_blood_group']));
        $gKey = $isFfpUnit ? 'FFP' : ($rawBg !== '' ? $rawBg : 'Unknown');
        if (!isset($groupedUnits[$gKey])) {
            $groupedUnits[$gKey] = [];
        }
        $groupedUnits[$gKey][] = $u;
    }
    $sortedGrpKeys = [];
    foreach ($grpOrder as $gk) {
        if (isset($groupedUnits[$gk])) {
            $sortedGrpKeys[] = $gk;
        }
    }
    foreach (array_keys($groupedUnits) as $gk) {
        if (!in_array($gk, $sortedGrpKeys, true)) {
            $sortedGrpKeys[] = $gk;
        }
    }
    $autoOpenAll = ($bgFilter !== '' || $barcodeFilter !== '' || count($sortedGrpKeys) <= 1);
    ?>
    <div class="p-2" id="invGroupedContainer">
        <?php if (empty($units)): ?>
            <div class="text-center text-muted py-4">No blood units match these filters.</div>
        <?php else: ?>
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2 px-1">
                <span class="small text-muted fw-semibold">
                    Showing <strong><?= count($units) ?></strong> bag(s) in <strong><?= count($sortedGrpKeys) ?></strong> group(s) — click any group to open/close
                </span>
                <button type="button" id="invExpandAllBtn" class="btn btn-sm btn-outline-dark py-0 px-2 fw-semibold" style="font-size:0.78rem;">
                    <i class="bi bi-arrows-expand me-1"></i><span><?= $autoOpenAll ? 'Collapse All' : 'Expand All' ?></span>
                </button>
            </div>
            <?php
            $globalRowNum = (int)$pg['offset'];
            foreach ($sortedGrpKeys as $gKey):
                $gUnits = $groupedUnits[$gKey];
                $gCount = count($gUnits);
                $isFfpGrp = ($gKey === 'FFP');
                $isNegGrp = (!$isFfpGrp && str_contains($gKey, '-'));
                $grpCssCls = $isFfpGrp ? 'grp-ffp' : ($isNegGrp ? 'grp-neg' : 'grp-pos');
                $gDates = [];
                foreach ($gUnits as $gu) {
                    $ts = strtotime((string)($gu['collection_datetime'] ?? ''));
                    if ($ts) {
                        $gDates[] = $ts;
                    }
                }
                $dateRangeTxt = '';
                if (!empty($gDates)) {
                    $dMin = date('d/m/Y', min($gDates));
                    $dMax = date('d/m/Y', max($gDates));
                    $dateRangeTxt = ($dMin === $dMax) ? $dMin : ($dMin . ' → ' . $dMax);
                }
                $gBadgeBg = $isFfpGrp ? 'bg-info text-dark' : ($isNegGrp ? 'bg-danger text-white' : 'bg-success text-white');
                $gLabelDisp = $isFfpGrp ? 'FFP' : format_blood_group($gKey);
            ?>
            <details class="inv-grp-details <?= $grpCssCls ?>" <?= $autoOpenAll ? 'open' : '' ?>>
                <summary class="inv-grp-summary">
                    <div class="d-flex align-items-center flex-wrap gap-2">
                        <span class="badge <?= $gBadgeBg ?> px-2 py-1" style="min-width:54px; font-size:0.8rem;"><?= e($gLabelDisp) ?></span>
                        <span class="badge bg-light text-dark border"><?= $gCount ?> <?= $gCount === 1 ? 'Bag' : 'Bags' ?></span>
                        <?php if ($dateRangeTxt !== ''): ?>
                        <span class="small text-muted"><i class="bi bi-calendar3 me-1"></i><?= e($dateRangeTxt) ?></span>
                        <?php endif; ?>
                    </div>
                    <span class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:0.75rem; pointer-events:none;">
                        <i class="bi bi-chevron-down inv-grp-chev me-1"></i><span class="inv-grp-toggle-lbl"></span>
                    </span>
                </summary>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 small inv-grp-table">
                        <thead class="table-light">
                            <tr>
                                <?php if ($showInvCheckCol): ?>
                                <th style="width:36px;" class="text-center">
                                    <input type="checkbox" class="form-check-input inv-grp-pick-all" title="Select all bags in <?= e($gLabelDisp) ?>">
                                </th>
                                <?php endif; ?>
                                <th style="width:36px;">#</th>
                                <th>Unit Barcode</th>
                                <th>Group</th>
                                <th>Component</th>
                                <th>Supplier / Source</th>
                                <th>Collected</th>
                                <th>Expiry (FEFO)</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($gUnits as $u):
                            $globalRowNum++;
                            $daysLeft = (int)floor((strtotime($u['expiry_date']) - strtotime(date('Y-m-d'))) / 86400);
                            $invBag = bbms_display_bag_no($u['barcode']);
                            $canPickIssue = ($u['inventory_status'] === 'Available' && $daysLeft >= 0 && has_perm('issues.view'));
                            $canDiscardRow = ($canDiscardInv && !in_array($u['inventory_status'], ['Issued', 'Discarded', 'Transferred'], true));
                            $canPickRow = $canPickIssue || $canDiscardRow;
                            $bagDispLbl = $invBag !== '' ? $invBag : ($u['donation_code'] . ' (No Bag #)');
                            $grpDispLbl = format_blood_group($u['confirmed_blood_group'] ?: $u['initial_blood_group']);
                            $expDispLbl = format_date($u['expiry_date']);
                            $srcInfo = bbms_describe_unit_source($u);
                            $invRowSearch = strtolower(trim($bagDispLbl . ' ' . $u['barcode'] . ' ' . $u['donation_code'] . ' ' . $grpDispLbl . ' ' . $u['short_code'] . ' ' . $u['component_name'] . ' ' . $srcInfo['name'] . ' ' . $srcInfo['path'] . ' ' . $u['inventory_status']));
                        ?>
                            <tr class="inv-unit-row <?= $canPickRow ? 'inv-pickable-row' : '' ?>" data-bg="<?= e($u['confirmed_blood_group'] ?: $u['initial_blood_group']) ?>" data-search="<?= e($invRowSearch) ?>">
                                <?php if ($showInvCheckCol): ?>
                                <td class="text-center">
                                    <?php if ($canPickRow): ?>
                                    <input type="checkbox"
                                           class="form-check-input inv-bag-chk"
                                           value="<?= (int)$u['id'] ?>"
                                           data-bag-label="<?= e($bagDispLbl) ?>"
                                           data-group="<?= e($grpDispLbl) ?>"
                                           data-comp="<?= e($u['short_code']) ?>"
                                           data-expiry="<?= e($expDispLbl) ?>">
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <td class="text-muted fw-semibold inv-row-num"><?= $globalRowNum ?></td>
                                <td>
                                    <a href="<?= e(url('pages/inventory.php?view=' . $u['id'])) ?>" class="fw-bold text-decoration-none"><?= $invBag !== '' ? '<code>' . e($invBag) . '</code>' : '<span class="text-muted">No Bag #</span>' ?></a>
                                    <div class="text-muted"><?= e($u['donation_code']) ?></div>
                                </td>
                                <td><?= blood_group_badge($u['confirmed_blood_group'] ?: $u['initial_blood_group']) ?></td>
                                <td><strong><?= e($u['short_code']) ?></strong> (<?= (int)$u['volume_ml'] ?> mL)</td>
                                <td>
                                    <div class="fw-semibold text-dark"><?= e($srcInfo['name']) ?></div>
                                    <span class="badge <?= e($srcInfo['badge_cls']) ?>" style="font-size:0.68rem;"><?= e($srcInfo['path']) ?></span>
                                </td>
                                <td><?= format_date($u['collection_datetime']) ?></td>
                                <td>
                                    <strong><?= $expDispLbl ?></strong>
                                    <?php if ($daysLeft < 0): ?>
                                        <div class="text-danger fw-semibold">Expired</div>
                                    <?php elseif ($daysLeft <= 15): ?>
                                        <div class="<?= $daysLeft <= 7 ? 'text-warning' : 'text-info-emphasis' ?> fw-semibold"><?= $daysLeft ?>d left</div>
                                    <?php endif; ?>
                                </td>
                                <td><?= status_badge($u['inventory_status']) ?></td>
                                <td>
                                    <div class="d-inline-flex gap-1 align-items-center">
                                        <?php if ($isExpiryView || ($statusFilter === 'Discarded' && ($u['expiry_date'] < date('Y-m-d') || in_array($u['inventory_status'], ['Expired', 'Discarded'], true)))): ?>
                                            <?php if (has_any_perm(['inventory.edit', 'inventory.adjust_stock'])): ?>
                                            <button type="button"
                                                    class="btn btn-sm btn-primary py-0 px-2 btn-inv-fix-expiry text-nowrap"
                                                    data-unit-id="<?= (int)$u['id'] ?>"
                                                    data-bag-label="<?= e($bagDispLbl) ?>"
                                                    data-group="<?= e($grpDispLbl) ?>"
                                                    data-comp="<?= e($u['short_code']) ?>"
                                                    data-expiry="<?= e($expDispLbl) ?>">
                                                    <i class="bi bi-arrow-counterclockwise me-1"></i><?= $daysLeft < 0 ? 'Reverse / Fix Expiry' : 'Extend Expiry' ?>
                                            </button>
                                            <?php endif; ?>
                                            <a href="<?= e(url('pages/donations.php?print_label=' . $u['id'])) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2">Label</a>
                                            <a href="<?= e(url('pages/inventory.php?view=' . $u['id'])) ?>" class="btn btn-sm btn-outline-primary py-0 px-2 text-nowrap" title="Full Bag History, Supplier &amp; Purchase Details"><i class="bi bi-clock-history me-1"></i>History</a>
                                            <?php if ($canDiscardRow): ?>
                                            <button type="button"
                                                    class="btn btn-sm btn-danger py-0 px-2 btn-inv-discard"
                                                    data-unit-id="<?= (int)$u['id'] ?>"
                                                    data-bag-label="<?= e($bagDispLbl) ?>"
                                                    data-group="<?= e($grpDispLbl) ?>"
                                                    data-comp="<?= e($u['short_code']) ?>"
                                                    data-expiry="<?= e($expDispLbl) ?>">
                                                Discard
                                            </button>
                                            <?php endif; ?>
                                        <?php elseif ($isDiscardMode): ?>
                                            <?php if ($canDiscardRow): ?>
                                            <button type="button"
                                                    class="btn btn-sm btn-danger py-0 px-2 btn-inv-discard"
                                                    data-unit-id="<?= (int)$u['id'] ?>"
                                                    data-bag-label="<?= e($bagDispLbl) ?>"
                                                    data-group="<?= e($grpDispLbl) ?>"
                                                    data-comp="<?= e($u['short_code']) ?>"
                                                    data-expiry="<?= e($expDispLbl) ?>">
                                                <i class="bi bi-trash me-1"></i>Discard
                                            </button>
                                            <?php else: ?>
                                            <span class="text-muted small">—</span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <?php if ($canPickIssue): ?>
                                            <button type="button"
                                                    class="btn btn-sm btn-success py-0 px-2 btn-inv-issue"
                                                    data-unit-id="<?= (int)$u['id'] ?>"
                                                    data-bag-label="<?= e($bagDispLbl) ?>"
                                                    data-group="<?= e($grpDispLbl) ?>"
                                                    data-comp="<?= e($u['short_code']) ?>"
                                                    data-expiry="<?= e($expDispLbl) ?>">
                                                Issue
                                            </button>
                                            <?php endif; ?>
                                            <a href="<?= e(url('pages/donations.php?print_label=' . $u['id'])) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2">Label</a>
                                            <a href="<?= e(url('pages/inventory.php?view=' . $u['id'])) ?>" class="btn btn-sm btn-outline-primary py-0 px-2 text-nowrap" title="Full Bag History, Supplier &amp; Purchase Details"><i class="bi bi-clock-history me-1"></i>History</a>
                                            <?php if ($canDiscardRow): ?>
                                            <button type="button"
                                                    class="btn btn-sm btn-danger py-0 px-2 btn-inv-discard"
                                                    data-unit-id="<?= (int)$u['id'] ?>"
                                                    data-bag-label="<?= e($bagDispLbl) ?>"
                                                    data-group="<?= e($grpDispLbl) ?>"
                                                    data-comp="<?= e($u['short_code']) ?>"
                                                    data-expiry="<?= e($expDispLbl) ?>">
                                                Discard
                                            </button>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <script>
    document.addEventListener("DOMContentLoaded", function () {
        const expBtn = document.getElementById("invExpandAllBtn");
        if (expBtn) {
            expBtn.addEventListener("click", function () {
                const items = Array.from(document.querySelectorAll(".inv-grp-details"));
                const anyClosed = items.some(d => !d.open);
                items.forEach(d => { d.open = anyClosed; });
                const lbl = expBtn.querySelector("span");
                if (lbl) lbl.textContent = anyClosed ? "Collapse All" : "Expand All";
            });
        }
        document.querySelectorAll(".inv-grp-pick-all").forEach(function (master) {
            master.addEventListener("change", function () {
                const tbl = master.closest("table");
                if (!tbl) return;
                tbl.querySelectorAll(".inv-bag-chk").forEach(function (cb) {
                    cb.checked = master.checked;
                    cb.dispatchEvent(new Event("change", { bubbles: true }));
                });
            });
        });
    });
    </script>
    <div class="p-3 pt-0"><?= render_pagination($pg, 'pages/inventory.php') ?></div>
</div>

<!-- Advanced Filters & Export CSV (Bottom / Toggleable) -->
<div class="bbms-card mt-3 bbms-no-print" id="invBottomControlsCard">
    <div class="bbms-card-header py-2 px-3 d-flex justify-content-between align-items-center flex-wrap gap-2" style="cursor:pointer;" id="invBottomFilterHeader">
        <span class="small fw-bold"><i class="bi bi-sliders me-1"></i>Advanced Filters &amp; Export CSV</span>
        <div class="d-flex gap-2 align-items-center" onclick="event.stopPropagation();">
            <?php if (has_perm('inventory.export')): ?>
            <a href="<?= e(url('pages/inventory.php?' . http_build_query(array_merge($_GET, ['export' => 'csv'])))) ?>" class="btn btn-sm btn-outline-success py-0 px-2"><i class="bi bi-download me-1"></i>Export CSV</a>
            <?php endif; ?>
            <button type="button" class="btn btn-sm btn-outline-dark py-0 px-2" id="invBottomFilterToggleBtn">Show / Hide</button>
        </div>
    </div>
    <div class="p-3 d-none" id="invBottomFilterBody">
        <form method="get" class="row g-2 align-items-end">
            <?php if ($excludeFfp): ?><input type="hidden" name="exclude_ffp" value="1"><?php endif; ?>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold">Bag # / Supplier / Donor</label>
                <input type="text" name="barcode" class="form-control form-control-sm" value="<?= e($barcodeFilter) ?>" placeholder="Bag #, Supplier or Donor...">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold">Blood Group</label>
                <select name="blood_group" class="form-select form-select-sm" data-no-search="1">
                    <option value="">All</option>
                    <?php foreach ($bloodGroups as $bg): ?>
                    <option value="<?= e($bg) ?>" <?= $bgFilter === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold">Component</label>
                <select name="component_id" class="form-select form-select-sm" data-no-search="1">
                    <option value="0">All</option>
                    <?php foreach ($components as $cp): ?>
                    <option value="<?= (int)$cp['id'] ?>" <?= $compFilter === (int)$cp['id'] ? 'selected' : '' ?>><?= e($cp['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold">Status</label>
                <select name="status" class="form-select form-select-sm" data-no-search="1">
                    <option value="">All Statuses</option>
                    <?php foreach (['Available','Reserved','Testing Pending','Quarantine','Processing','Issued','Returned Pending Inspection','Discard Pending','Discarded','Expired','Recalled','Transferred'] as $st): ?>
                    <option value="<?= $st ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= $st ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-1">
                <label class="form-label small fw-semibold" title="Show stock expiring within N days">Exp &le; Days</label>
                <input type="number" min="1" max="3650" name="expiring" class="form-control form-control-sm" value="<?= ctype_digit($expWindow) ? e($expWindow) : '' ?>" placeholder="e.g. 10">
            </div>
            <div class="col-6 col-md-1">
                <label class="form-label small fw-semibold">Order</label>
                <select name="sort" class="form-select form-select-sm" data-no-search="1">
                    <option value="collected_asc" <?= $sortMode === 'collected_asc' ? 'selected' : '' ?>>Collected ↑ (Oldest First)</option>
                    <option value="collected_desc" <?= $sortMode === 'collected_desc' ? 'selected' : '' ?>>Collected ↓ (Newest First)</option>
                    <option value="fefo" <?= $sortMode === 'fefo' ? 'selected' : '' ?>>FEFO (Expiring Soonest)</option>
                    <option value="newest" <?= $sortMode === 'newest' ? 'selected' : '' ?>>Entry ↓ (Latest Added)</option>
                </select>
            </div>
            <div class="col-12 col-md-2 d-flex gap-1">
                <button type="submit" class="btn btn-sm btn-blood flex-fill"><i class="bi bi-search me-1"></i>Search</button>
                <a href="<?= e(url('pages/inventory.php')) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
            </div>
        </form>
    </div>
</div>

<?php if (!empty($invPendingUnits)): ?>
<div class="bbms-card mt-3 border border-warning" id="invPendingSection">
    <div class="bbms-card-header bg-warning-subtle text-dark fw-bold d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span>
            <i class="bi bi-hourglass-split text-warning me-2"></i>
            Pending Stock (پینڈنگ اسٹاک<?= $bgFilter !== '' ? ' — ' . e(format_blood_group($bgFilter)) : '' ?>)
            <span class="small fw-normal text-muted ms-1">Approve before issuing to a patient</span>
        </span>
        <div class="d-flex align-items-center gap-2">
            <span class="badge bg-warning text-dark"><?= count($invPendingUnits) ?> Pending</span>
            <a href="<?= e(url('pages/pending_stock.php' . ($bgFilter !== '' ? '?blood_group=' . urlencode($bgFilter) : ''))) ?>" class="btn btn-sm btn-warning text-dark fw-semibold py-0 px-2">
                Pending Stock Page
            </a>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small" id="invPendingTable" data-sortable="1">
            <thead class="table-warning">
                <tr>
                    <th>Unit Barcode / Supplier</th>
                    <th>Group</th>
                    <th>Component</th>
                    <th>Collected</th>
                    <th>Expiry</th>
                    <th>Status</th>
                    <th data-no-sort="1">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($invPendingUnits as $pu):
                    $pBag = bbms_display_bag_no($pu['barcode']);
                    $pBg = (string)($pu['confirmed_blood_group'] ?: $pu['initial_blood_group']);
                ?>
                <tr class="table-warning">
                    <td>
                        <a href="<?= e(url('pages/inventory.php?view=' . (int)$pu['id'])) ?>" class="fw-bold text-decoration-none">
                            <?= $pBag !== '' ? '<code>' . e($pBag) . '</code>' : '<span class="text-muted">No Bag #</span>' ?>
                        </a>
                        <div class="text-muted"><?= e($pu['supplier_name'] ?: '—') ?></div>
                    </td>
                    <td><?= blood_group_badge($pBg) ?></td>
                    <td><strong><?= e($pu['comp_code']) ?></strong> (<?= (int)$pu['volume_ml'] ?> mL)</td>
                    <td data-sort-val="<?= e((string)strtotime((string)$pu['collection_datetime'])) ?>"><?= e(format_date($pu['collection_datetime'])) ?></td>
                    <td data-sort-val="<?= e((string)strtotime((string)$pu['expiry_date'])) ?>"><strong><?= e(format_date($pu['expiry_date'])) ?></strong></td>
                    <td><span class="badge bg-warning text-dark">Pending Stock</span></td>
                    <td>
                        <div class="d-inline-flex gap-1 align-items-center">
                            <a href="<?= e(url('pages/inventory.php?view=' . (int)$pu['id'])) ?>" class="btn btn-sm btn-outline-primary py-0 px-2">Label</a>
                            <?php if ($canVerifyPendingInv): ?>
                            <form method="post" class="d-inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="approve_pending_unit">
                                <input type="hidden" name="unit_id" value="<?= (int)$pu['id'] ?>">
                                <input type="hidden" name="return_qs" value="<?= e($_SERVER['QUERY_STRING'] ?? '') ?>">
                                <button type="submit" class="btn btn-sm btn-success py-0 px-2 fw-semibold">Approve</button>
                            </form>
                            <form method="post" class="d-inline" onsubmit="return confirm('Reject and discard this pending bag?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="discard_pending_unit">
                                <input type="hidden" name="unit_id" value="<?= (int)$pu['id'] ?>">
                                <input type="hidden" name="return_qs" value="<?= e($_SERVER['QUERY_STRING'] ?? '') ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2">Discard</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- Bag Issue Type Choice Modal -->
<div class="modal fade" id="invIssueModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold"><i class="bi bi-droplet-half text-danger me-1"></i>Issue Blood Bag(s)</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <div class="small bg-light border rounded p-2 mb-3">
                    <div>Selected: <strong id="invIssueBagLbl">—</strong></div>
                    <div class="text-muted" id="invIssueMetaRow">Group: <strong id="invIssueGrpLbl">—</strong> &bull; <span id="invIssueCompLbl">—</span> &bull; Exp: <span id="invIssueExpLbl">—</span></div>
                </div>
                <div class="d-grid gap-2">
                    <a href="#" id="invGoPatientIssue" class="btn btn-blood fw-semibold">
                        <i class="bi bi-file-earmark-medical me-1"></i>Single Patient Issue &amp; Report
                    </a>
                    <a href="#" id="invGoBulkSale" class="btn btn-outline-dark fw-semibold">
                        <i class="bi bi-truck me-1"></i>Bulk Stock Out / Party Sale
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Direct Discard Bags Modal (No Issue, No Khata, No Payment) -->
<?php if ($canDiscardInv): ?>
<div class="modal fade" id="invDiscardModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2 bg-danger-subtle">
                <h6 class="modal-title fw-bold text-danger"><i class="bi bi-trash me-1"></i>Discard Selected Blood Bag(s)</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="discard_bulk">
                <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('inv_discard_bulk')) ?>">
                <input type="hidden" name="discard_unit_ids" id="invDiscardUnitIds" value="">
                <input type="hidden" name="return_qs" value="<?= e($_SERVER['QUERY_STRING'] ?? '') ?>">
                <div class="modal-body p-3 small">
                    <div class="bg-light border rounded p-2 mb-3">
                        <div>Bags to Discard: <strong id="invDiscardBagsSummary" class="text-danger">—</strong></div>
                    </div>
                    <div class="alert alert-warning py-2 px-3 small mb-3">
                        <i class="bi bi-info-circle me-1"></i>Selected bag(s) will be removed directly from Available Stock (<strong>Discarded</strong>). No patient issue, bill, khata, or cash entry will be created.
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold mb-1">Discard Reason *</label>
                        <select name="reason_category" class="form-select form-select-sm" data-no-search="1" required>
                            <option value="Expired">Expired</option>
                            <option value="Damaged bag">Damaged bag</option>
                            <option value="Contaminated">Contaminated</option>
                            <option value="Failed screening">Failed screening</option>
                            <option value="Temperature excursion">Temperature excursion</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                    <div>
                        <label class="form-label small fw-semibold mb-1">Note (Optional)</label>
                        <input type="text" name="reason_details" class="form-control form-control-sm" placeholder="Optional reason note...">
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-danger fw-semibold"><i class="bi bi-trash me-1"></i>Confirm Discard</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Reverse / Update Expiry Date Modal -->
<?php if (has_any_perm(['inventory.edit', 'inventory.adjust_stock'])): ?>
<div class="modal fade" id="invFixExpiryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2 bg-primary-subtle">
                <h6 class="modal-title fw-bold text-primary"><i class="bi bi-arrow-counterclockwise me-1"></i>Reverse / Update Expiry Date</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_expiry_date">
                <input type="hidden" name="unit_id" id="invFixExpUnitId" value="">
                <input type="hidden" name="return_qs" value="<?= e($_SERVER['QUERY_STRING'] ?? '') ?>">
                <div class="modal-body p-3 small">
                    <div class="bg-light border rounded p-2 mb-3">
                        <div>Bag: <strong id="invFixExpBagLbl" class="text-dark">—</strong></div>
                        <div class="text-muted">Current Expiry: <strong id="invFixExpOldDate" class="text-danger">—</strong></div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold mb-1">New Expiry Date * (DD/MM/YYYY)</label>
                        <input type="text" name="new_expiry_date" id="invFixExpNewDate" data-pk-date="1" class="form-control form-control-sm fw-bold" placeholder="DD/MM/YYYY" required>
                    </div>
                    <div>
                        <label class="form-label small fw-semibold mb-1">Reason / Note *</label>
                        <input type="text" name="reason" id="invFixExpReason" class="form-control form-control-sm" value="Expiry date corrected / restored to Ready Stock" required>
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-primary fw-semibold"><i class="bi bi-check2-circle me-1"></i>Save &amp; Restore Bag</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const modalEl = document.getElementById("invIssueModal");
    if (!modalEl || typeof bootstrap === "undefined") return;
    const modal = new bootstrap.Modal(modalEl);
    const discardModalEl = document.getElementById("invDiscardModal");
    const discardModal = discardModalEl ? new bootstrap.Modal(discardModalEl) : null;
    const fixExpModalEl = document.getElementById("invFixExpiryModal");
    const fixExpModal = fixExpModalEl ? new bootstrap.Modal(fixExpModalEl) : null;
    const patBase = ' . json_encode(url('pages/quick_issue.php?unit_ids=')) . ';
    const bulkBase = ' . json_encode(url('pages/bulk_sale.php?unit_ids=')) . ';
    const bulkBar = document.getElementById("invBulkBar");
    const selCount = document.getElementById("invSelCount");
    const selCountBtn = document.getElementById("invSelCountBtn");
    const discardCountBtn = document.getElementById("invDiscardCountBtn");
    const pickAll = document.getElementById("invPickAll");
    const issueSelBtn = document.getElementById("invIssueSelectedBtn");
    const discardSelBtn = document.getElementById("invDiscardSelectedBtn");
    const clearSelBtn = document.getElementById("invClearSelBtn");

    function getCheckedBoxes() {
        return Array.from(document.querySelectorAll(".inv-bag-chk:checked"));
    }
    function readItemFromEl(el) {
        return {
            id: el.value || el.getAttribute("data-unit-id") || "",
            bag: el.getAttribute("data-bag-label") || "",
            group: el.getAttribute("data-group") || "",
            comp: el.getAttribute("data-comp") || "",
            expiry: el.getAttribute("data-expiry") || ""
        };
    }
    function syncSelectionUI() {
        const checked = getCheckedBoxes();
        const n = checked.length;
        if (selCount) selCount.textContent = String(n);
        if (selCountBtn) selCountBtn.textContent = String(n);
        if (discardCountBtn) discardCountBtn.textContent = String(n);
        if (bulkBar) bulkBar.classList.toggle("d-none", n === 0);
        document.querySelectorAll(".inv-bag-chk").forEach(function(cb){
            const tr = cb.closest("tr");
            if (tr) tr.classList.toggle("table-primary", cb.checked);
        });
        if (pickAll) {
            const allChks = document.querySelectorAll(".inv-bag-chk");
            pickAll.checked = allChks.length > 0 && checked.length === allChks.length;
        }
    }
    function openIssueModalForItems(items) {
        if (!items || !items.length) return;
        const ids = items.map(function(i){ return i.id; }).join(",");
        if (items.length === 1) {
            document.getElementById("invIssueBagLbl").textContent = items[0].bag;
            document.getElementById("invIssueGrpLbl").textContent = items[0].group;
            document.getElementById("invIssueCompLbl").textContent = items[0].comp;
            document.getElementById("invIssueExpLbl").textContent = items[0].expiry;
            document.getElementById("invIssueMetaRow").classList.remove("d-none");
        } else {
            document.getElementById("invIssueBagLbl").textContent = items.length + " Bags (" + items.map(function(i){ return i.group + " " + i.bag; }).join(", ") + ")";
            document.getElementById("invIssueMetaRow").classList.add("d-none");
        }
        document.getElementById("invGoPatientIssue").href = patBase + encodeURIComponent(ids);
        document.getElementById("invGoBulkSale").href = bulkBase + encodeURIComponent(ids);
        modal.show();
    }
    function openDiscardModalForItems(items) {
        if (!discardModal || !items || !items.length) return;
        const ids = items.map(function(i){ return i.id; }).join(",");
        const idsInp = document.getElementById("invDiscardUnitIds");
        const sumEl = document.getElementById("invDiscardBagsSummary");
        if (idsInp) idsInp.value = ids;
        if (sumEl) {
            sumEl.textContent = items.length + " Bag(s): " + items.map(function(i){ return i.group + " " + i.comp + " (" + i.bag + ")"; }).join(", ");
        }
        discardModal.show();
    }

    document.querySelectorAll(".inv-bag-chk").forEach(function(cb){
        cb.addEventListener("change", syncSelectionUI);
    });
    if (pickAll) {
        pickAll.addEventListener("change", function(){
            document.querySelectorAll(".inv-bag-chk").forEach(function(cb){ cb.checked = pickAll.checked; });
            syncSelectionUI();
        });
    }
    if (clearSelBtn) {
        clearSelBtn.addEventListener("click", function(){
            document.querySelectorAll(".inv-bag-chk").forEach(function(cb){ cb.checked = false; });
            syncSelectionUI();
        });
    }
    if (issueSelBtn) {
        issueSelBtn.addEventListener("click", function(){
            openIssueModalForItems(getCheckedBoxes().map(readItemFromEl));
        });
    }
    if (discardSelBtn) {
        discardSelBtn.addEventListener("click", function(){
            openDiscardModalForItems(getCheckedBoxes().map(readItemFromEl));
        });
    }
    document.querySelectorAll(".btn-inv-issue").forEach(function(btn){
        btn.addEventListener("click", function(){
            openIssueModalForItems([readItemFromEl(btn)]);
        });
    });
    document.querySelectorAll(".btn-inv-discard").forEach(function(btn){
        btn.addEventListener("click", function(){
            openDiscardModalForItems([readItemFromEl(btn)]);
        });
    });
    document.querySelectorAll(".btn-inv-fix-expiry").forEach(function(btn){
        btn.addEventListener("click", function(){
            if (!fixExpModal) return;
            const item = readItemFromEl(btn);
            document.getElementById("invFixExpUnitId").value = item.id;
            document.getElementById("invFixExpBagLbl").textContent = item.bag + " [" + item.group + " " + item.comp + "]";
            document.getElementById("invFixExpOldDate").textContent = item.expiry;
            document.getElementById("invFixExpNewDate").value = item.expiry;
            fixExpModal.show();
        });
    });

    const quickSearchInp = document.getElementById("invQuickSearch");
    const quickBgSel = document.getElementById("invQuickBg");
    function applyInvQuickFilter() {
        const q = (quickSearchInp ? quickSearchInp.value : "").trim().toLowerCase();
        const bg = quickBgSel ? quickBgSel.value : "";
        let visNo = 1;
        document.querySelectorAll("#invUnitsTable tr.inv-unit-row").forEach(function(tr){
            const okQ = !q || (tr.getAttribute("data-search") || "").indexOf(q) !== -1;
            const okBg = !bg || (tr.getAttribute("data-bg") || "") === bg;
            const show = okQ && okBg;
            tr.style.display = show ? "" : "none";
            if (show) {
                const nc = tr.querySelector(".inv-row-num");
                if (nc) nc.textContent = visNo++;
            }
        });
    }
    if (quickSearchInp) quickSearchInp.addEventListener("input", applyInvQuickFilter);
    if (quickBgSel) quickBgSel.addEventListener("change", applyInvQuickFilter);

    const btmBody = document.getElementById("invBottomFilterBody");
    const btmHdr = document.getElementById("invBottomFilterHeader");
    const btmBtn = document.getElementById("invBottomFilterToggleBtn");
    const topFilterBtn = document.getElementById("invTopFilterToggleBtn");
    const btmCard = document.getElementById("invBottomControlsCard");
    function toggleBottomFilters(forceOpen, scrollToIt) {
        if (!btmBody) return;
        const nextOpen = (typeof forceOpen === "boolean") ? forceOpen : btmBody.classList.contains("d-none");
        btmBody.classList.toggle("d-none", !nextOpen);
        if (btmBtn) btmBtn.textContent = nextOpen ? "Hide" : "Show / Hide";
        if (nextOpen && scrollToIt && btmCard) {
            btmCard.scrollIntoView({ behavior: "smooth", block: "nearest" });
        }
    }
    if (btmHdr) {
        btmHdr.addEventListener("click", function(){ toggleBottomFilters(); });
    }
    if (btmBtn) {
        btmBtn.addEventListener("click", function(){ toggleBottomFilters(); });
    }
    if (topFilterBtn) {
        topFilterBtn.addEventListener("click", function(){ toggleBottomFilters(true, true); });
    }
});
</script>';
include __DIR__ . '/../includes/layout_end.php'; ?>
