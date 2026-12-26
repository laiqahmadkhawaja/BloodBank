<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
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
    } elseif ($action === 'restore_discard_unit') {
        require_any_perm(['discards.approve', 'inventory.edit', 'inventory.adjust_stock']);
        $dscId = (int)($_POST['discard_id'] ?? 0);
        $newExpRaw = trim((string)($_POST['new_expiry_date'] ?? ''));
        $newExp = bbms_parse_date($newExpRaw, '') ?: '';
        $reason = trim((string)($_POST['reason'] ?? 'Restored from Discards to Ready Stock'));
        if ($newExp === '') {
            set_flash('danger', 'Please enter a valid new Expiry Date (DD/MM/YYYY).');
            redirect('pages/discards.php');
        }
        $dsc = db_fetch_one(
            "SELECT bd.*, bu.barcode, bu.inventory_status, bu.storage_location_id, bu.expiry_date
             FROM blood_discards bd
             INNER JOIN blood_units bu ON bu.id = bd.blood_unit_id
             WHERE bd.id = ?",
            [$dscId],
            'i'
        );
        if (!$dsc) {
            set_flash('danger', 'Discard record not found.');
            redirect('pages/discards.php');
        }
        db_begin();
        try {
            db_exec(
                "UPDATE blood_units
                 SET inventory_status = 'Available', expiry_date = ?, is_quarantined = 0, quarantine_reason = NULL, is_reserved = 0
                 WHERE id = ?",
                [$newExp, (int)$dsc['blood_unit_id']],
                'si'
            );
            $restNote = mb_substr(trim((string)$dsc['reason_details'] . ' [Restored to Available on ' . date('d/m/Y') . ', New Exp: ' . format_date($newExp) . ($reason !== '' ? ' — ' . $reason : '') . ']'), 0, 500);
            db_exec(
                "UPDATE blood_discards SET status = 'Rejected', reason_details = ? WHERE id = ?",
                [$restNote, $dscId],
                'si'
            );
            db_insert(
                "INSERT INTO inventory_movements (blood_unit_id, movement_type, from_status, to_status, from_location_id, to_location_id, reference_type, reference_id, reason, performed_by)
                 VALUES (?, 'Adjustment', ?, 'Available', ?, ?, 'discard_restore', ?, ?, ?)",
                [(int)$dsc['blood_unit_id'], (string)$dsc['inventory_status'], (int)$dsc['storage_location_id'], (int)$dsc['storage_location_id'], $dscId, $reason, $uid]
            );
            audit_log('DISCARD_RESTORED_TO_STOCK', 'discards', (int)$dsc['blood_unit_id'], (string)$dsc['barcode'], [
                'old_status' => $dsc['inventory_status'],
                'old_expiry' => $dsc['expiry_date'],
            ], [
                'new_status' => 'Available',
                'new_expiry' => $newExp,
                'reason' => $reason,
            ]);
            db_commit();
            set_flash('success', "Bag {$dsc['barcode']} restored to Available Stock with new Expiry Date " . format_date($newExp) . ".");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Restore failed: ' . $e->getMessage());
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
$fromInput = trim((string)($_GET['from'] ?? ''));
$toInput = trim((string)($_GET['to'] ?? ''));
$fromDate = $fromInput !== '' ? (bbms_parse_date($fromInput) ?? '') : '';
$toDate = $toInput !== '' ? (bbms_parse_date($toInput) ?? '') : '';
$bgFilter = trim((string)($_GET['blood_group'] ?? ''));
$reasonFilter = trim((string)($_GET['reason_category'] ?? ''));
$qFilter = trim((string)($_GET['q'] ?? ''));
$bloodGroupsList = ['A+', 'B+', 'O+', 'AB+', 'A-', 'B-', 'O-', 'AB-'];

$discardableUnits = db_fetch_all(
    "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.inventory_status, bu.expiry_date,
            bc.short_code, COALESCE(d.full_name, '') AS source_name, COALESCE(d.donor_type, '') AS donor_type
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     LEFT JOIN donations don ON don.id = bu.donation_id
     LEFT JOIN donors d ON d.id = don.donor_id
     WHERE bu.is_deleted = 0 AND bu.inventory_status NOT IN ('Issued','Discarded','Transferred')
     ORDER BY FIELD(bu.inventory_status,'Discard Pending','Expired','Quarantine','Testing Pending','Available','Reserved'), bu.expiry_date ASC
     LIMIT 300"
);

$dscWhere = ["1=1"];
$dscParams = [];
if ($fromDate !== '') {
    $dscWhere[] = "DATE(bd.discard_datetime) >= ?";
    $dscParams[] = $fromDate;
}
if ($toDate !== '') {
    $dscWhere[] = "DATE(bd.discard_datetime) <= ?";
    $dscParams[] = $toDate;
}
if ($bgFilter !== '' && in_array($bgFilter, $bloodGroupsList, true)) {
    $dscWhere[] = "bd.blood_group = ?";
    $dscParams[] = $bgFilter;
}
if ($reasonFilter !== '' && in_array($reasonFilter, $discardReasons, true)) {
    $dscWhere[] = "bd.reason_category = ?";
    $dscParams[] = $reasonFilter;
}
if ($qFilter !== '') {
    $like = '%' . $qFilter . '%';
    $dscWhere[] = "(bu.barcode LIKE ? OR bd.discard_code LIKE ? OR bd.reason_category LIKE ? OR bd.reason_details LIKE ? OR COALESCE(d.full_name, '') LIKE ? OR COALESCE(bd.witness_name, '') LIKE ?)";
    array_push($dscParams, $like, $like, $like, $like, $like, $like);
}
$dscWhereSql = implode(' AND ', $dscWhere);

$discards = db_fetch_all(
    "SELECT bd.*, bu.barcode, bu.collection_datetime, bu.expiry_date, bu.created_at AS unit_created_at, bc.short_code,
            COALESCE(don.donation_code, '') AS donation_code,
            COALESCE(d.full_name, '') AS source_name,
            COALESCE(d.donor_type, '') AS donor_type,
            u.full_name AS init_name,
            ap.full_name AS approver_name
     FROM blood_discards bd
     INNER JOIN blood_units bu ON bu.id = bd.blood_unit_id
     INNER JOIN blood_components bc ON bc.id = bd.component_id
     LEFT JOIN donations don ON don.id = bu.donation_id
     LEFT JOIN donors d ON d.id = don.donor_id
     LEFT JOIN users u ON u.id = bd.initiated_by
     LEFT JOIN users ap ON ap.id = bd.approved_by
     WHERE {$dscWhereSql}
     ORDER BY bd.discard_datetime DESC, bd.id DESC
     LIMIT 300",
    $dscParams
);

$page_title = 'Blood Discard & Wastage Management';
$page_subtitle = 'Search expired & discarded blood bags by date, blood group, or supplier/donor name';
$breadcrumbs = [['label' => 'Quality & Compliance'], ['label' => 'Discards']];
$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . (has_perm('discards.create') ? '<button type="button" id="dscTopToggleBtn" class="btn btn-sm btn-danger fw-semibold"><i class="bi bi-trash3 me-1"></i>Discard</button>' : '')
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark fw-semibold"><i class="bi bi-printer me-1"></i>Print</button>'
    . '</div>';
include __DIR__ . '/../includes/layout_start.php';
?>

<?php if (has_perm('discards.create')): ?>
<!-- Initiate Blood Unit Discard (Hidden behind top "Discard" button unless opened or ?unit_id= passed) -->
<div class="bbms-card bbms-confirm-banner mb-3 bbms-no-print <?= $preUnitId > 0 ? '' : 'd-none' ?>" id="dscInitiateCard">
    <div class="bbms-card-header py-2 px-3 d-flex justify-content-between align-items-center">
        <span class="fw-bold text-danger"><i class="bi bi-trash3-fill me-2"></i>Initiate Blood Unit Discard</span>
        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="dscInitCloseBtn">Close</button>
    </div>
    <div class="p-3" id="dscInitiateBody">
        <form method="post" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="initiate_discard">
            <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('init_discard')) ?>">
            <div class="col-12 col-md-4">
                <label class="form-label small fw-semibold mb-1">Select Unit * (Bag # / Group / Supplier)</label>
                <input type="text" class="form-control form-control-sm mb-1" placeholder="Filter bag #, group, supplier..." data-filter-select="dscUnitSelect">
                <select name="blood_unit_id" id="dscUnitSelect" class="form-select form-select-sm" required>
                    <option value="">-- Choose Unit --</option>
                    <?php foreach ($discardableUnits as $du):
                        $duBag = bbms_display_bag_no($du['barcode'] ?? '') ?: $du['barcode'];
                        $duBg = $du['confirmed_blood_group'] ?: $du['initial_blood_group'];
                        $duSrc = trim((string)($du['source_name'] ?? ''));
                    ?>
                    <option value="<?= (int)$du['id'] ?>" <?= (int)$du['id'] === $preUnitId ? 'selected' : '' ?>>
                        <?= e($duBag) ?> [<?= e(format_blood_group($duBg)) ?> <?= e($du['short_code']) ?>]<?= $duSrc !== '' ? ' — ' . e($duSrc) : '' ?> (<?= e($du['inventory_status']) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-3">
                <label class="form-label small fw-semibold mb-1">Discard Reason Category *</label>
                <select name="reason_category" class="form-select form-select-sm" required>
                    <?php foreach ($discardReasons as $dr): ?>
                    <option value="<?= e($dr) ?>"><?= e($dr) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-3">
                <label class="form-label small fw-semibold mb-1">Witness Name</label>
                <input type="text" name="witness_name" class="form-control form-control-sm" placeholder="Optional / Per SOP">
            </div>
            <div class="col-12 col-md-2">
                <button type="submit" class="btn btn-sm btn-danger w-100 fw-semibold">Confirm Discard</button>
            </div>
            <div class="col-12 col-md-8">
                <label class="form-label small fw-semibold mb-1">Detailed Reason / Biohazard Notes *</label>
                <textarea name="reason_details" class="form-control form-control-sm" rows="2" required placeholder="Mandatory explanation for audit trail..."></textarea>
            </div>
            <?php if (has_perm('discards.approve')): ?>
            <div class="col-12 col-md-4">
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" name="approve_now" id="dscApproveNow" value="1">
                    <label class="form-check-label small fw-semibold" for="dscApproveNow">Approve &amp; finalize discard immediately</label>
                </div>
            </div>
            <?php endif; ?>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Search & Filter Bar (Top) -->
<div class="bbms-card p-3 mb-3 bbms-no-print">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
        <span class="small fw-bold text-danger"><i class="bi bi-search me-1"></i>Search Expired / Discarded Bags (تاریخ، گروپ یا سپلائر / ڈونر کے نام سے تلاش کریں)</span>
        <div class="d-flex gap-1 flex-wrap align-items-center">
            <?php
            $dscKeepQs = ($bgFilter !== '' ? '&blood_group=' . urlencode($bgFilter) : '')
                . ($reasonFilter !== '' ? '&reason_category=' . urlencode($reasonFilter) : '')
                . ($qFilter !== '' ? '&q=' . urlencode($qFilter) : '');
            ?>
            <a href="<?= e(url('pages/discards.php?from=' . urlencode(date('d/m/Y')) . '&to=' . urlencode(date('d/m/Y')) . $dscKeepQs)) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" style="font-size:0.75rem;">Today</a>
            <a href="<?= e(url('pages/discards.php?from=' . urlencode(date('d/m/Y', strtotime('-6 days'))) . '&to=' . urlencode(date('d/m/Y')) . $dscKeepQs)) ?>" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.75rem;">Last 7 Days</a>
            <a href="<?= e(url('pages/discards.php?from=' . urlencode(date('d/m/Y', strtotime('-29 days'))) . '&to=' . urlencode(date('d/m/Y')) . $dscKeepQs)) ?>" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.75rem;">Last 30 Days</a>
            <a href="<?= e(url('pages/discards.php')) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:0.75rem;">All Records</a>
        </div>
    </div>
    <form method="get" class="row g-2 align-items-end">
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">From Date</label>
            <input type="text" name="from" data-pk-date="1" class="form-control form-control-sm" value="<?= e($fromDate !== '' ? date('d/m/Y', strtotime($fromDate)) : '') ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">To Date</label>
            <input type="text" name="to" data-pk-date="1" class="form-control form-control-sm" value="<?= e($toDate !== '' ? date('d/m/Y', strtotime($toDate)) : '') ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Blood Group</label>
            <select name="blood_group" id="dscBgFilter" class="form-select form-select-sm" data-no-search="1">
                <option value="">All Groups</option>
                <?php foreach ($bloodGroupsList as $bgOpt): ?>
                <option value="<?= e($bgOpt) ?>" <?= $bgFilter === $bgOpt ? 'selected' : '' ?>><?= e(format_blood_group($bgOpt)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Reason Category</label>
            <select name="reason_category" class="form-select form-select-sm" data-no-search="1">
                <option value="">All Reasons</option>
                <?php foreach ($discardReasons as $drOpt): ?>
                <option value="<?= e($drOpt) ?>" <?= $reasonFilter === $drOpt ? 'selected' : '' ?>><?= e($drOpt) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-md-2">
            <label class="form-label small fw-semibold mb-1">Supplier / Donor / Bag #</label>
            <input type="text" name="q" id="dscLiveSearch" class="form-control form-control-sm" value="<?= e($qFilter) ?>" placeholder="Shahid, Mansha, Bag #...">
        </div>
        <div class="col-12 col-md-2 d-flex gap-1">
            <button type="submit" class="btn btn-sm btn-danger flex-fill fw-semibold"><i class="bi bi-search me-1"></i>Search</button>
            <a href="<?= e(url('pages/discards.php')) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
        </div>
    </form>
</div>

<!-- Discard & Wastage Register (Main Screen) -->
<div class="bbms-card mb-3">
    <div class="bbms-card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-trash3 text-danger me-2"></i>Discard &amp; Wastage Register</span>
        <span class="badge bg-dark" id="dscVisibleCount"><?= count($discards) ?> <?= count($discards) === 1 ? 'Bag' : 'Bags' ?></span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small" id="discardsRegisterTable" data-sortable="1">
            <thead class="table-light">
                <tr>
                    <th style="width:36px;" data-no-sort="1" data-row-num="1">#</th>
                    <th>Discard # / Date</th>
                    <th>Unit / Bag #</th>
                    <th>Supplier / Donor</th>
                    <th>Reason</th>
                    <th>Status</th>
                    <th data-no-sort="1">Action / By</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($discards)): ?>
                <tr><td colspan="7" class="text-center text-muted py-4">No discard records match these search filters.</td></tr>
            <?php else: foreach ($discards as $idx => $ds):
                $dispDscBag = bbms_display_bag_no($ds['barcode'] ?? '');
                $bagText = $dispDscBag !== '' ? $dispDscBag : (string)$ds['barcode'];
                $srcName = trim((string)($ds['source_name'] ?? ''));
                $srcKind = ($ds['donor_type'] ?? '') === 'External Purchase' ? 'Purchase' : ($srcName !== '' ? 'Donor' : '');
                $searchStr = strtolower(trim($ds['discard_code'] . ' ' . $bagText . ' ' . $ds['barcode'] . ' ' . $ds['blood_group'] . ' ' . format_blood_group($ds['blood_group']) . ' ' . $ds['short_code'] . ' ' . $srcName . ' ' . $ds['reason_category'] . ' ' . $ds['reason_details'] . ' ' . date('d/m/Y', strtotime($ds['discard_datetime']))));
            ?>
                <tr class="dsc-reg-row" data-bg="<?= e($ds['blood_group']) ?>" data-search="<?= e($searchStr) ?>">
                    <td class="text-muted fw-semibold dsc-row-num"><?= $idx + 1 ?></td>
                    <td data-sort-val="<?= (int)strtotime($ds['discard_datetime']) ?>">
                        <code><?= e($ds['discard_code']) ?></code>
                        <div class="text-muted"><?= format_datetime($ds['discard_datetime']) ?></div>
                    </td>
                    <td data-sort-val="<?= e(strtolower($bagText . ' ' . $ds['blood_group'])) ?>">
                        <code><?= e($bagText) ?></code>
                        <?= blood_group_badge($ds['blood_group']) ?>
                        <span class="badge bg-light text-dark border"><?= e($ds['short_code']) ?></span>
                    </td>
                    <td data-sort-val="<?= e(strtolower($srcName)) ?>">
                        <?php $purExpRow = null; if ($srcName !== ''):
                            $isPurchDsc = (($ds['donor_type'] ?? '') === 'External Purchase');
                            $inDateRaw = (string)($ds['collection_datetime'] ?: ($ds['unit_created_at'] ?? ''));
                            $purExpRow = $isPurchDsc ? bbms_find_purchase_expense_for_unit([
                                'id' => (int)$ds['blood_unit_id'],
                                'barcode' => (string)$ds['barcode'],
                                'donation_code' => (string)($ds['donation_code'] ?? ''),
                                'donor_name' => $srcName,
                                'donor_type' => (string)($ds['donor_type'] ?? ''),
                                'collection_datetime' => (string)($ds['collection_datetime'] ?? ''),
                                'created_at' => (string)($ds['unit_created_at'] ?? ''),
                            ]) : null;
                        ?>
                        <div class="fw-semibold"><a href="<?= e(url('pages/party_ledger.php?mode=party&party=' . urlencode($srcName))) ?>" target="_blank" rel="noopener" class="text-decoration-none text-reset"><?= e($srcName) ?></a></div>
                        <small class="text-muted">
                            <?= e($srcKind) ?>
                            <?php if ($inDateRaw !== ''): ?>&bull; In: <?= e(format_date($inDateRaw)) ?><?php endif; ?>
                            <?php if ($purExpRow && !empty($purExpRow['id'])): ?>
                                &bull; <a href="<?= e(url('pages/purchase_bill.php?id=' . (int)$purExpRow['id'])) ?>" target="_blank" rel="noopener" class="text-decoration-none fw-semibold"><i class="bi bi-receipt"></i> Bill</a>
                            <?php endif; ?>
                        </small>
                        <?php else: ?>
                        <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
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
                        <div class="d-flex align-items-center flex-wrap gap-1">
                            <?php if (!empty($purExpRow['id'])): ?>
                            <a href="<?= e(url('pages/purchase_bill.php?id=' . (int)$purExpRow['id'])) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary py-0 px-2 text-nowrap" title="Open Purchase Bill"><i class="bi bi-receipt me-1"></i>Bill</a>
                            <?php endif; ?>
                            <?php if ($ds['status'] === 'Approved' && has_any_perm(['discards.approve', 'inventory.edit', 'inventory.adjust_stock'])): ?>
                            <button type="button"
                                    class="btn btn-sm btn-success fw-semibold py-0 px-2 text-nowrap dsc-btn-restore"
                                    data-dsc-id="<?= (int)$ds['id'] ?>"
                                    data-bag="<?= e($bagText) ?>"
                                    data-expiry="<?= e(!empty($ds['expiry_date']) ? date('d/m/Y', strtotime((string)$ds['expiry_date'])) : date('d/m/Y', strtotime('+7 days'))) ?>"
                                    title="Reverse Discard & Fix Expiry">
                                <i class="bi bi-arrow-counterclockwise me-1"></i>Reverse
                            </button>
                            <?php endif; ?>
                            <span class="text-muted"><?= e($ds['approver_name'] ?: $ds['init_name']) ?></span>
                        </div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Reverse / Restore Discarded Bag Modal -->
<div class="modal fade bbms-no-print" id="dscRestoreModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <form method="post" class="modal-content" onsubmit="return confirm('Restore this discarded bag back to Available Stock with the new expiry date?');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="restore_discard_unit">
            <input type="hidden" name="discard_id" id="dscRestId" value="">
            <div class="modal-header py-2 bg-success-subtle">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-arrow-counterclockwise me-1"></i>Reverse / Restore Bag</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="mb-2 p-2 rounded bg-light border">
                    Bag: <strong id="dscRestBag">—</strong>
                </div>
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">New Expiry Date * (DD/MM/YYYY)</label>
                    <input type="text" name="new_expiry_date" id="dscRestExpiry" data-pk-date="1" class="form-control form-control-sm fw-bold" required>
                </div>
                <div class="mb-1">
                    <label class="form-label fw-semibold mb-1">Reason *</label>
                    <input type="text" name="reason" class="form-control form-control-sm" value="Restored from Discards to Ready Stock" required>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-success fw-semibold">Restore to Stock</button>
            </div>
        </form>
    </div>
</div>
<script>
document.addEventListener("DOMContentLoaded", function () {
    const restModEl = document.getElementById("dscRestoreModal");
    if (!restModEl || typeof bootstrap === "undefined") return;
    const restMod = new bootstrap.Modal(restModEl);
    document.querySelectorAll(".dsc-btn-restore").forEach(function (btn) {
        btn.addEventListener("click", function () {
            document.getElementById("dscRestId").value = btn.dataset.dscId || "";
            document.getElementById("dscRestBag").textContent = btn.dataset.bag || "—";
            document.getElementById("dscRestExpiry").value = btn.dataset.expiry || "";
            restMod.show();
        });
    });
});
</script>
<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function () {
    const liveInp = document.getElementById("dscLiveSearch");
    const bgSel = document.getElementById("dscBgFilter");
    const countEl = document.getElementById("dscVisibleCount");
    function applyDscLiveFilter() {
        const q = (liveInp ? liveInp.value : "").trim().toLowerCase();
        const bg = bgSel ? bgSel.value : "";
        let visNo = 1;
        document.querySelectorAll("#discardsRegisterTable tr.dsc-reg-row").forEach(function (tr) {
            const okQ = !q || (tr.getAttribute("data-search") || "").indexOf(q) !== -1;
            const okBg = !bg || (tr.getAttribute("data-bg") || "") === bg;
            const show = okQ && okBg;
            tr.style.display = show ? "" : "none";
            if (show) {
                const nc = tr.querySelector(".dsc-row-num");
                if (nc) nc.textContent = visNo++;
            }
        });
        if (countEl) {
            const n = visNo - 1;
            countEl.textContent = n + (n === 1 ? " Bag" : " Bags");
        }
    }
    if (liveInp) liveInp.addEventListener("input", applyDscLiveFilter);
    if (bgSel) bgSel.addEventListener("change", applyDscLiveFilter);

    const topBtn = document.getElementById("dscTopToggleBtn");
    const closeBtn = document.getElementById("dscInitCloseBtn");
    const initCard = document.getElementById("dscInitiateCard");
    if (topBtn && initCard) {
        topBtn.addEventListener("click", function () {
            initCard.classList.toggle("d-none");
        });
    }
    if (closeBtn && initCard) {
        closeBtn.addEventListener("click", function () {
            initCard.classList.add("d-none");
        });
    }
});
</script>';
?>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
