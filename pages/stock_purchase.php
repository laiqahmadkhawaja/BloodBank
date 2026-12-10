<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('inventory.create');

bbms_simple_defaults_ensure();
$bloodGroups = get_blood_groups();
$components = db_fetch_all("SELECT * FROM blood_components WHERE is_deleted = 0 AND is_active = 1 ORDER BY id ASC");
$methods = bbms_get_screening_methods();
$paymentMethods = get_lookups('payment_method');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $postAction = $_POST['action'] ?? '';
    $uid = (int)current_user()['id'];

    if ($postAction === 'approve_pending_unit') {
        try {
            $cnt = bbms_approve_pending_purchase_units([(int)($_POST['unit_id'] ?? 0)], $uid);
            set_flash('success', "Approved {$cnt} Pending Stock bag into Available Stock.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/stock_purchase.php');
    } elseif ($postAction === 'approve_pending_bulk') {
        try {
            $cnt = bbms_approve_pending_purchase_units($_POST['pending_unit_ids'] ?? [], $uid);
            set_flash('success', "Approved {$cnt} Pending Stock bag(s) into Available Stock.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/stock_purchase.php');
    } elseif ($postAction === 'discard_pending_unit') {
        try {
            $cnt = bbms_discard_pending_purchase_units([(int)($_POST['unit_id'] ?? 0)], $uid);
            set_flash('warning', "Pending bag ({$cnt}) rejected and marked Discarded.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/stock_purchase.php');
    }

    $subToken = $_POST['sub_token'] ?? '';
    if (!consume_submission_token('stock_purchase', $subToken)) {
        set_flash('warning', 'Duplicate submission prevented.');
        redirect('pages/stock_purchase.php');
    }

    $stockDestination = (($_POST['stock_destination'] ?? 'available') === 'pending') ? 'pending' : 'available';

    $supplierName = trim((string)($_POST['supplier_name'] ?? 'External Blood Bank'));
    $purchaseDate = bbms_parse_date((string)($_POST['purchase_date'] ?? ''), date('Y-m-d'));
    $invoiceRef = trim((string)($_POST['supplier_ref'] ?? ''));
    $paymentMethod = trim((string)($_POST['payment_method'] ?? 'Cash'));
    $isDuePurchase = (stripos($paymentMethod, 'Due') !== false);
    $recordExpense = !empty($_POST['record_expense']) || $isDuePurchase;
    $notes = trim((string)($_POST['notes'] ?? ''));

    $rowBgs = $_POST['row_blood_group'] ?? [];
    $rowComps = $_POST['row_component_id'] ?? [];
    $rowQtys = $_POST['row_qty'] ?? [];
    $rowBags = $_POST['row_bag_numbers'] ?? [];
    $rowExps = $_POST['row_expiry'] ?? [];
    $rowMethods = $_POST['row_screening'] ?? [];
    $rowRates = $_POST['row_rate'] ?? [];

    db_begin();
    try {
        $uid = (int)current_user()['id'];
        $donorId = bbms_get_or_create_purchase_donor($supplierName);
        $mainLocId = bbms_get_main_available_location_id();

        $totalBagsAdded = 0;
        $totalCost = 0.0;
        $addedCodes = [];

        foreach ($rowBgs as $idx => $bg) {
            $bg = trim((string)$bg);
            $qty = max(0, (int)($rowQtys[$idx] ?? 0));
            if ($bg === '' || $qty <= 0) {
                continue;
            }
            if (!in_array($bg, $bloodGroups, true) && $bg !== 'FFP') {
                throw new RuntimeException("Invalid blood group '{$bg}' on row " . ($idx + 1));
            }
            $compId = (int)($rowComps[$idx] ?? 0);
            if ($bg === 'FFP') {
                $comp = db_fetch_one("SELECT * FROM blood_components WHERE code = 'FFP' AND is_deleted = 0 LIMIT 1")
                    ?: db_fetch_one("SELECT * FROM blood_components WHERE id = ? AND is_deleted = 0", [$compId], 'i');
            } else {
                $comp = db_fetch_one("SELECT * FROM blood_components WHERE id = ? AND is_deleted = 0", [$compId], 'i')
                    ?: db_fetch_one("SELECT * FROM blood_components WHERE code = 'WB' AND is_deleted = 0 LIMIT 1");
            }
            $shelfDays = (int)($comp['default_shelf_life_days'] ?? 35);
            $expDate = bbms_parse_date((string)($rowExps[$idx] ?? ''), date('Y-m-d', strtotime("+{$shelfDays} days")));
            $methodKey = (($rowMethods[$idx] ?? 'simple') === 'elisa') ? 'elisa' : 'simple';
            $unitRate = max(0, (float)($rowRates[$idx] ?? 0));

            $customBags = array_values(array_filter(array_map('trim', explode(',', (string)($rowBags[$idx] ?? '')))));

            $donCode = next_document_number('donation');
            $donId = db_insert(
                "INSERT INTO donations (donation_code, donor_id, donation_date, donation_time, donation_type, collection_location, collection_staff_id, medical_officer_id, status, reaction_recorded, notes, created_by)
                 VALUES (?, ?, ?, CURTIME(), 'External Purchase', ?, ?, ?, 'Collected', 1, ?, ?)",
                [$donCode, $donorId, $purchaseDate, $supplierName, $uid, $uid, trim("Bulk Purchase {$invoiceRef} {$notes}"), $uid]
            );

            for ($i = 0; $i < $qty; $i++) {
                $hasCustomBag = !empty($customBags[$i]);
                if ($hasCustomBag) {
                    $bagCode = $customBags[$i];
                    $dup = db_fetch_val("SELECT id FROM blood_units WHERE barcode = ? OR unit_code = ? LIMIT 1", [$bagCode, $bagCode]);
                    if ($dup) {
                        throw new RuntimeException("Blood Bag Number '{$bagCode}' already exists.");
                    }
                } else {
                    // Leave bag number blank in UI/reports using collision-free internal NOBAG key
                    do {
                        $bagCode = 'NOBAG-' . date('y') . '-' . strtoupper(bin2hex(random_bytes(4)));
                        $dupInt = db_fetch_val("SELECT id FROM blood_units WHERE barcode = ? OR unit_code = ? LIMIT 1", [$bagCode, $bagCode]);
                    } while ($dupInt);
                }

                $qr = json_encode(['unit' => $bagCode, 'src' => 'purchase', 'supplier' => $supplierName, 'bg' => $bg, 'exp' => $expDate]);
                $isFfpRow = ($bg === 'FFP');
                $abo = $isFfpRow ? 'FFP' : preg_replace('/[+-]/', '', $bg);
                $rh = $isFfpRow ? 'Plasma' : (str_ends_with($bg, '-') ? 'Negative' : 'Positive');
                $mLabel = ($methodKey === 'elisa') ? 'ELISA' : 'Simple';
                $isPendingSave = ($stockDestination === 'pending');

                $unitId = db_insert(
                    "INSERT INTO blood_units (unit_code, barcode, qr_data, donation_id, donor_id, component_id, is_component, collection_datetime, collection_staff_id, bag_type, anticoagulant_type, volume_ml, initial_blood_group, confirmed_blood_group, abo_group, rh_factor, group_status, testing_status, processing_status, inventory_status, storage_location_id, expiry_date, is_quarantined, quarantine_reason, notes)
                     VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, 'Purchased Bag', 'CPDA-1', 450, ?, ?, ?, ?, ?, ?, 'Not Applicable', ?, ?, ?, ?, ?, ?)",
                    [
                        $bagCode,
                        $bagCode,
                        $qr,
                        $donId,
                        $donorId,
                        (int)$comp['id'],
                        $purchaseDate . ' ' . date('H:i:s'),
                        $uid,
                        $bg,
                        $isPendingSave ? $bg : null,
                        $isPendingSave ? $abo : null,
                        $isPendingSave ? $rh : null,
                        $isPendingSave ? 'Confirmed' : 'Pending',
                        'Pending',
                        'Testing Pending',
                        $mainLocId,
                        $expDate,
                        $isPendingSave ? 1 : 0,
                        $isPendingSave ? 'Pending Stock Verification / Inspection' : null,
                        ($isPendingSave ? 'Pending Stock' : 'Purchased') . ' from ' . $supplierName . " [Method: {$mLabel}]" . ($unitRate > 0 ? ' @ ' . $unitRate : ''),
                    ]
                );

                if (!$isPendingSave) {
                    bbms_apply_unit_screening_steps($unitId, $bagCode, $bg, $methodKey, 'Non-Reactive', $uid);
                }

                record_inventory_movement([
                    'blood_unit_id' => $unitId,
                    'from_status' => null,
                    'to_status' => $isPendingSave ? 'Testing Pending' : 'Available',
                    'from_location_id' => null,
                    'to_location_id' => $mainLocId,
                    'transaction_type' => 'Collection',
                    'reference_type' => 'purchase',
                    'reference_id' => $donId,
                    'reference_code' => $donCode,
                    'reason' => ($isPendingSave ? 'Pending stock entry' : 'Bulk purchase') . " from {$supplierName}" . ($invoiceRef !== '' ? " (Ref: {$invoiceRef})" : ''),
                ]);

                $totalBagsAdded++;
                $totalCost += $unitRate;
                $dispBag = bbms_display_bag_no($bagCode);
                $addedCodes[] = ($dispBag !== '' ? $dispBag . ' ' : '') . '(' . format_blood_group($bg) . ')';
            }
        }

        if ($totalBagsAdded === 0) {
            throw new RuntimeException('Please add at least one blood group row with quantity >= 1.');
        }

        if ($recordExpense && $totalCost > 0) {
            $expCode = next_document_number('expense');
            $isDuePurchase = (stripos($paymentMethod, 'Due') !== false);
            $expStatus = $isDuePurchase ? 'Pending Approval' : 'Approved';
            $expApprovedBy = $isDuePurchase ? null : $uid;
            $expApprovedAt = $isDuePurchase ? null : date('Y-m-d H:i:s');
            $expDesc = ($isDuePurchase ? '[PAYMENT DUE] ' : '') . "Purchased {$totalBagsAdded} blood bag(s): " . implode(', ', array_slice($addedCodes, 0, 8));
            db_insert(
                "INSERT INTO expenses (expense_code, expense_date, category, amount, payment_method, vendor_name, reference_no, description, created_by, approved_by, approved_at, status)
                 VALUES (?, ?, 'Blood Bags Purchase', ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$expCode, $purchaseDate, $totalCost, $paymentMethod, $supplierName, $invoiceRef, $expDesc, $uid, $expApprovedBy, $expApprovedAt, $expStatus]
            );
        }

        audit_log('BULK_STOCK_PURCHASE', 'inventory', null, $supplierName, null, ['bags' => $totalBagsAdded, 'cost' => $totalCost, 'destination' => $stockDestination]);
        db_commit();
        if ($stockDestination === 'pending') {
            set_flash('warning', "Saved {$totalBagsAdded} bag(s) to PENDING STOCK (not yet in Available Stock). Review & approve from Pending Stock menu or below: " . implode(', ', $addedCodes));
        } else {
            set_flash('success', "Added {$totalBagsAdded} purchased blood bag(s) directly to Available Stock: " . implode(', ', $addedCodes));
        }
        redirect('pages/stock_purchase.php');
    } catch (Throwable $e) {
        db_rollback();
        set_flash('danger', $e->getMessage());
        redirect('pages/stock_purchase.php');
    }
}

$pendingStockUnits = bbms_get_pending_stock_units();

$recentPurchases = db_fetch_all(
    "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.expiry_date, bu.inventory_status, bu.collection_datetime,
            d.full_name AS supplier_name, bc.short_code AS comp_code
     FROM blood_units bu
     INNER JOIN donors d ON d.id = bu.donor_id
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0 AND d.donor_type = 'External Purchase'
     ORDER BY bu.id DESC LIMIT 15"
);

$page_title = 'Bulk Stock Purchase (Stock In)';
$page_subtitle = 'اکٹھا بلڈ اسٹاک خریدیں — Buy 1, 2, 3 or multiple blood bags and add straight to Available Stock';
$breadcrumbs = [['label' => 'Buy Stock (Bulk In)']];
$page_actions = '<a href="' . e(url('pages/pending_stock.php')) . '" class="btn btn-sm btn-warning text-dark fw-semibold"><i class="bi bi-hourglass-split me-1"></i>Pending Stock (' . count($pendingStockUnits) . ')</a>';
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <div class="col-lg-8">
        <div class="bbms-card p-4">
            <form method="post" id="purchaseForm">
                <?= csrf_field() ?>
                <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('stock_purchase')) ?>">

                <div class="row g-2 mb-3">
                    <div class="col-md-5">
                        <label class="form-label small fw-semibold">Supplier / External Blood Bank *</label>
                        <input type="text" name="supplier_name" class="form-control" value="External Blood Bank" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Purchase Date</label>
                        <input type="text" name="purchase_date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y')) ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Bill / Reference #</label>
                        <input type="text" name="supplier_ref" class="form-control" placeholder="Optional bill #">
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold small">Blood Bags Purchased (Add Multiple Rows or Quantities)</span>
                    <button type="button" class="btn btn-sm btn-outline-primary" id="addPurchaseRow"><i class="bi bi-plus-lg me-1"></i>Add Row</button>
                </div>

                <div class="table-responsive border rounded mb-3">
                    <table class="table table-sm align-middle mb-0" id="purchaseRowsTable">
                        <thead class="table-light small">
                            <tr>
                                <th>Blood Group</th>
                                <th>Component</th>
                                <th style="width:75px;">Qty</th>
                                <th>Bag #s (Leave Blank if None)</th>
                                <th>Screening</th>
                                <th style="width:145px;">Expiry Date</th>
                                <th style="width:95px;">Unit Cost</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody id="purchaseTbody">
                            <?php
                            $presetBg = trim((string)($_GET['blood_group'] ?? ''));
                            if (($_GET['preset'] ?? '') === 'ffp') {
                                $presetBg = 'FFP';
                            }
                            if ($presetBg !== '' && !in_array($presetBg, $bloodGroups, true) && $presetBg !== 'FFP') {
                                $presetBg = '';
                            }
                            $isFfpPreset = ($presetBg === 'FFP');
                            ?>
                            <tr class="purchase-row">
                                <td>
                                    <select name="row_blood_group[]" class="form-select form-select-sm sp-bg-sel" data-no-search="1" style="min-width:115px;" required>
                                        <?php foreach ($bloodGroups as $bg): ?><option value="<?= e($bg) ?>" <?= $presetBg === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option><?php endforeach; ?>
                                        <option value="FFP" <?= $isFfpPreset ? 'selected' : '' ?>>FFP (Plasma — Separate Stock)</option>
                                    </select>
                                </td>
                                <td>
                                    <select name="row_component_id[]" class="form-select form-select-sm sp-comp-sel" data-no-search="1" style="min-width:80px;">
                                        <?php foreach ($components as $cp):
                                            $selComp = $isFfpPreset ? ($cp['code'] === 'FFP') : ($cp['code'] === 'WB');
                                        ?>
                                        <option value="<?= (int)$cp['id'] ?>" data-code="<?= e($cp['code']) ?>" <?= $selComp ? 'selected' : '' ?>><?= e($cp['short_code']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td><input type="number" name="row_qty[]" class="form-control form-control-sm qty-in" value="2" min="1" max="50" required></td>
                                <td><input type="text" name="row_bag_numbers[]" class="form-control form-control-sm" placeholder="Blank = No Bag #"></td>
                                <td>
                                    <select name="row_screening[]" class="form-select form-select-sm">
                                        <option value="simple">Simple</option>
                                        <option value="elisa">ELISA</option>
                                    </select>
                                </td>
                                <td><input type="text" name="row_expiry[]" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y', strtotime('+35 days'))) ?>" required></td>
                                <td><input type="number" step="0.01" name="row_rate[]" class="form-control form-control-sm rate-in" value="2500" min="0"></td>
                                <td><button type="button" class="btn btn-sm btn-outline-danger remove-row"><i class="bi bi-x"></i></button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="row g-2 align-items-center mb-3 bg-light p-2 rounded border">
                    <div class="col-md-4">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="record_expense" id="recExp" value="1" checked>
                            <label class="form-check-label small fw-semibold" for="recExp">Record Purchase Expense</label>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <select name="payment_method" id="spPayMethod" class="form-select form-select-sm">
                            <?php foreach ($paymentMethods as $pm):
                                $lbl = $pm['item_label'];
                                $disp = stripos($lbl, 'Due') !== false ? 'Due — Payable (رقم دینی ہے)' : $lbl;
                            ?><option value="<?= e($lbl) ?>"><?= e($disp) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 text-end">
                        <span class="small text-muted">Total: </span>
                        <strong class="text-danger fs-6" id="purchaseGrandTotal">0.00</strong>
                    </div>
                    <div class="col-12 d-none small text-danger fw-semibold" id="spDueHint">
                        <i class="bi bi-arrow-up-right-circle me-1"></i>Payable Due (پیسے دینے ہیں): This amount will show separately in Due Payments under "To Pay Supplier".
                    </div>
                </div>

                <div class="mb-3">
                    <input type="text" name="notes" class="form-control form-control-sm" placeholder="Optional remarks about this stock purchase...">
                </div>

                <div class="d-flex flex-column flex-md-row gap-2">
                    <button type="submit" name="stock_destination" value="available" class="btn btn-blood btn-lg flex-fill">
                        <i class="bi bi-box-arrow-in-down me-2"></i>Add Purchased Bags to Available Stock
                    </button>
                    <button type="submit" name="stock_destination" value="pending" class="btn btn-warning text-dark btn-lg fw-semibold flex-fill">
                        <i class="bi bi-hourglass-split me-2"></i>Save as Pending Stock (پینڈنگ اسٹاک)
                    </button>
                </div>
            </form>
        </div>

        <?php if (!empty($pendingStockUnits)): ?>
        <div class="bbms-card mt-3 border border-warning" id="pendingStockSection">
            <div class="bbms-card-header bg-warning-subtle text-dark fw-bold d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><i class="bi bi-hourglass-split text-warning me-2"></i>Pending Stock Awaiting Approval (پینڈنگ اسٹاک — منظور کر کے دستیاب کریں)</span>
                <span class="badge bg-warning text-dark"><?= count($pendingStockUnits) ?> Pending</span>
            </div>
            <form method="post" id="pendingBulkForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="approve_pending_bulk">
                <div class="p-2 bg-light border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div class="form-check ms-2 mb-0">
                        <input class="form-check-input" type="checkbox" id="chkAllPending" checked>
                        <label class="form-check-label small fw-semibold" for="chkAllPending">Select All Pending Bags</label>
                    </div>
                    <button type="submit" class="btn btn-sm btn-success fw-semibold">
                        <i class="bi bi-check2-circle me-1"></i>Approve Selected &rarr; Move to Available Stock
                    </button>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 small">
                        <thead class="table-light">
                            <tr>
                                <th style="width:30px;">Pick</th>
                                <th>Date</th>
                                <th>Bag #</th>
                                <th>Group / Comp</th>
                                <th>Supplier</th>
                                <th>Expiry</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pendingStockUnits as $pu):
                                $pBag = bbms_display_bag_no($pu['barcode']);
                                $pBg = $pu['confirmed_blood_group'] ?: $pu['initial_blood_group'];
                            ?>
                            <tr>
                                <td><input type="checkbox" class="form-check-input pending-chk" name="pending_unit_ids[]" value="<?= (int)$pu['id'] ?>" checked></td>
                                <td><?= e(format_date($pu['collection_datetime'])) ?></td>
                                <td><?= $pBag !== '' ? '<code>' . e($pBag) . '</code>' : '<span class="text-muted">—</span>' ?></td>
                                <td><?= blood_group_badge($pBg) ?> <span class="badge bg-light text-dark border"><?= e($pu['comp_code']) ?></span></td>
                                <td><?= e($pu['supplier_name']) ?></td>
                                <td><?= e(format_date($pu['expiry_date'])) ?></td>
                                <td>
                                    <div class="d-flex gap-1">
                                        <button type="submit" form="approveSingle<?= (int)$pu['id'] ?>" class="btn btn-sm btn-success py-0 px-2 text-nowrap">Approve</button>
                                        <button type="submit" form="discardSingle<?= (int)$pu['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-2" title="Reject / Discard" onclick="return confirm('Discard this pending bag?');"><i class="bi bi-trash"></i></button>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </form>
            <?php foreach ($pendingStockUnits as $pu): ?>
            <form method="post" id="approveSingle<?= (int)$pu['id'] ?>" class="d-none">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="approve_pending_unit">
                <input type="hidden" name="unit_id" value="<?= (int)$pu['id'] ?>">
            </form>
            <form method="post" id="discardSingle<?= (int)$pu['id'] ?>" class="d-none">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="discard_pending_unit">
                <input type="hidden" name="unit_id" value="<?= (int)$pu['id'] ?>">
            </form>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <div class="fw-bold small mb-2"><i class="bi bi-bag-check text-success me-1"></i>Recently Purchased Bags</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0" style="font-size:0.8rem;">
                    <thead><tr><th>Bag #</th><th>Group</th><th>Supplier</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php foreach ($recentPurchases as $rp):
                            $dispBag = bbms_display_bag_no($rp['barcode']);
                        ?>
                        <tr>
                            <td><?= $dispBag !== '' ? '<code>' . e($dispBag) . '</code>' : '<span class="text-muted">—</span>' ?><br><span class="text-muted" style="font-size:0.7rem;">Exp: <?= e(format_date($rp['expiry_date'])) ?></span></td>
                            <td><?= blood_group_badge($rp['confirmed_blood_group'] ?: $rp['initial_blood_group']) ?></td>
                            <td><?= e($rp['supplier_name']) ?></td>
                            <td><?= status_badge($rp['inventory_status']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($recentPurchases)): ?><tr><td colspan="4" class="text-muted text-center py-3">No bulk purchases recorded yet.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const tbody = document.getElementById("purchaseTbody");
    const totalEl = document.getElementById("purchaseGrandTotal");
    function recalc() {
        let sum = 0;
        tbody.querySelectorAll("tr.purchase-row").forEach(function(tr){
            const q = parseFloat(tr.querySelector(".qty-in").value || "0");
            const r = parseFloat(tr.querySelector(".rate-in").value || "0");
            sum += (q * r);
        });
        totalEl.textContent = sum.toFixed(2);
    }
    document.getElementById("addPurchaseRow").addEventListener("click", function(){
        const first = tbody.querySelector("tr.purchase-row");
        const clone = first.cloneNode(true);
        clone.querySelector("input[name=\"row_bag_numbers[]\"]").value = "";
        const dInp = clone.querySelector("input[data-pk-date=\"1\"]");
        if (dInp) {
            delete dInp.dataset.pkWired;
        }
        tbody.appendChild(clone);
        if (window.initPkDates) window.initPkDates(clone);
        recalc();
    });
    const paySel = document.getElementById("spPayMethod");
    const dueHint = document.getElementById("spDueHint");
    if (paySel && dueHint) {
        const syncDueHint = () => dueHint.classList.toggle("d-none", paySel.value.toLowerCase().indexOf("due") === -1);
        paySel.addEventListener("change", syncDueHint);
        syncDueHint();
    }
    tbody.addEventListener("click", function(e){
        const btn = e.target.closest(".remove-row");
        if (btn && tbody.querySelectorAll("tr.purchase-row").length > 1) {
            btn.closest("tr").remove();
            recalc();
        }
    });
    tbody.addEventListener("change", function(e){
        const bgSel = e.target.closest(".sp-bg-sel");
        if (bgSel) {
            const tr = bgSel.closest("tr");
            const compSel = tr ? tr.querySelector(".sp-comp-sel") : null;
            if (compSel) {
                const targetCode = (bgSel.value === "FFP") ? "FFP" : "WB";
                Array.from(compSel.options).forEach(o => {
                    if (o.getAttribute("data-code") === targetCode) compSel.value = o.value;
                });
            }
        }
    });
    tbody.addEventListener("input", recalc);
    recalc();

    const chkAllPend = document.getElementById("chkAllPending");
    if (chkAllPend) {
        chkAllPend.addEventListener("change", function(){
            document.querySelectorAll(".pending-chk").forEach(cb => cb.checked = chkAllPend.checked);
        });
    }
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
