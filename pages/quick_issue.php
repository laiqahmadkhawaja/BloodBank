<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('issues.view');

bbms_simple_defaults_ensure();
$bloodGroups = get_blood_groups();
$paymentMethods = get_lookups('payment_method');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    require_perm('issues.issue');
    $uid = (int)current_user()['id'];

    if (($_POST['action'] ?? '') === 'quick_add_party') {
        try {
            $hosp = bbms_create_or_update_quick_hospital(
                (string)($_POST['quick_party_name'] ?? ''),
                (string)($_POST['quick_party_phone'] ?? ''),
                $uid
            );
            $verb = !empty($hosp['_created']) ? 'added & selected' : 'already existed — selected';
            set_flash('success', "Hospital / Regular Party '{$hosp['hospital_name']}' ({$hosp['hospital_code']}) {$verb}. Pick blood bag(s) below to issue.");
            redirect('pages/quick_issue.php?mode=existing&party=' . urlencode('H:' . (int)$hosp['id']));
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/quick_issue.php?mode=existing&add_party=1');
        }
    }

    $subToken = $_POST['sub_token'] ?? '';
    if (!consume_submission_token('quick_issue', $subToken)) {
        set_flash('warning', 'Duplicate issue submission blocked.');
        redirect('pages/quick_issue.php');
    }

    $patientMode = $_POST['patient_mode'] ?? 'new'; // new | existing | bulk_sale
    $existingPartyRaw = trim((string)($_POST['existing_patient_id'] ?? ''));
    $unitIds = array_unique(array_filter(array_map('intval', $_POST['unit_ids'] ?? [])));
    $discount = max(0, (float)($_POST['discount_amount'] ?? 0));
    $paidAmount = max(0, (float)($_POST['paid_amount'] ?? 0));
    $paymentMethod = trim((string)($_POST['payment_method'] ?? 'Cash'));
    $hospitalSel = trim((string)($_POST['hospital_id'] ?? '0'));
    $customHospitalName = trim((string)($_POST['custom_hospital_name'] ?? ''));
    $crossmatchMode = (($_POST['crossmatch_mode'] ?? 'compatible') === 'without') ? 'without' : 'compatible';
    $doctorName = trim((string)($_POST['doctor_name'] ?? 'Attending Physician'));
    $notes = trim((string)($_POST['notes'] ?? ''));

    if (empty($unitIds)) {
        set_flash('danger', 'Please select at least one available blood bag to issue/sell.');
        redirect('pages/quick_issue.php');
    }

    db_begin();
    try {
        $uid = (int)current_user()['id'];
        if ($customHospitalName !== '') {
            $hospitalId = bbms_get_or_create_custom_hospital($customHospitalName);
        } elseif ((int)$hospitalSel > 0) {
            $hospitalId = (int)$hospitalSel;
        } else {
            $hospitalId = bbms_get_or_create_walkin_hospital();
        }

        // Lock and validate all selected blood bags
        $selectedUnits = [];
        $subtotal = 0.0;
        foreach ($unitIds as $unitId) {
            $u = db_fetch_one(
                "SELECT bu.*, bc.code AS comp_code, bc.name AS comp_name, bc.default_price
                 FROM blood_units bu
                 INNER JOIN blood_components bc ON bc.id = bu.component_id
                 WHERE bu.id = ? AND bu.is_deleted = 0 FOR UPDATE",
                [$unitId],
                'i'
            );
            if (!$u) {
                throw new RuntimeException("Blood bag #{$unitId} not found.");
            }
            if ($u['expiry_date'] < date('Y-m-d')) {
                throw new RuntimeException("Bag #{$u['barcode']} is expired ({$u['expiry_date']}).");
            }
            if ($u['inventory_status'] !== 'Available' || $u['is_quarantined'] || $u['testing_status'] !== 'Approved') {
                throw new RuntimeException("Bag #{$u['barcode']} is not Available for issue (Status: {$u['inventory_status']}).");
            }
            $price = bbms_calculate_unit_sale_price($u);
            $u['_sale_price'] = $price;
            $subtotal += $price;
            $selectedUnits[] = $u;
        }

        $firstBg = $selectedUnits[0]['confirmed_blood_group'] ?: $selectedUnits[0]['initial_blood_group'];
        $firstCompId = (int)$selectedUnits[0]['component_id'];

        // Resolve or create Patient / Buyer
        if ($patientMode === 'existing') {
            if (str_starts_with($existingPartyRaw, 'H:')) {
                $selHospId = (int)substr($existingPartyRaw, 2);
                $selHosp = db_fetch_one("SELECT * FROM hospitals WHERE id = ? AND is_deleted = 0", [$selHospId], 'i');
                if (!$selHosp) {
                    throw new RuntimeException('Please select a valid Hospital / Regular Party.');
                }
                if ($customHospitalName === '') {
                    $hospitalId = $selHospId;
                }
                $patientId = bbms_get_or_create_hospital_account_patient($selHospId, $firstBg, $uid);
                $patientName = (string)$selHosp['hospital_name'];
                $patientBg = $firstBg;
                $doctorName = 'Hospital Order';
                $receiverName = trim((string)($_POST['received_by'] ?? '')) ?: $patientName;
            } else {
                $existingPatientId = str_starts_with($existingPartyRaw, 'P:')
                    ? (int)substr($existingPartyRaw, 2)
                    : (int)$existingPartyRaw;
                $pat = db_fetch_one("SELECT * FROM patients WHERE id = ? AND is_deleted = 0", [$existingPatientId], 'i');
                if (!$pat) {
                    throw new RuntimeException('Please select a valid Regular Party / Existing Patient.');
                }
                $patientId = (int)$pat['id'];
                $patientName = $pat['full_name'];
                $patientBg = $pat['blood_group'];
                $receiverName = trim((string)($_POST['received_by'] ?? '')) ?: $patientName;
            }
        } else {
            $patientName = trim((string)($_POST['new_patient_name'] ?? ''));
            $patientPhone = trim((string)($_POST['new_patient_phone'] ?? $_POST['receiver_phone'] ?? ''));
            $isBulkSale = ($patientMode === 'bulk_sale');
            $patientGender = $isBulkSale ? 'Other' : trim((string)($_POST['new_patient_gender'] ?? 'Male'));
            $patientAge = $isBulkSale ? 0 : max(0, min(120, (int)($_POST['new_patient_age'] ?? 30)));
            $patientBg = $isBulkSale ? $firstBg : (trim((string)($_POST['new_patient_blood_group'] ?? '')) ?: $firstBg);
            $diagnosis = $isBulkSale ? 'Direct / Bulk Blood Sale' : trim((string)($_POST['new_diagnosis'] ?? 'Blood Transfusion'));
            if ($isBulkSale) {
                $doctorName = 'Direct / Bulk Sale';
            }
            $receiverName = trim((string)($_POST['received_by'] ?? '')) ?: $patientName;

            if ($patientName === '') {
                throw new RuntimeException('Please enter Patient / Buyer Name.');
            }
            if (!in_array($patientBg, $bloodGroups, true) && $patientBg !== 'FFP') {
                $patientBg = $firstBg;
            }
            $linkKhata = !empty($_POST['link_existing_khata']);
            $matchedPat = $linkKhata
                ? bbms_find_matching_party_patient($patientName, $patientPhone, $hospitalId, $isBulkSale || $linkKhata)
                : null;
            if ($matchedPat) {
                $patientId = (int)$matchedPat['id'];
                if ($patientPhone !== '' && empty($matchedPat['contact_phone'])) {
                    db_exec("UPDATE patients SET contact_phone = ? WHERE id = ?", [$patientPhone, $patientId], 'si');
                }
            } else {
                $patCode = next_document_number('patient');
                $patientId = db_insert(
                    "INSERT INTO patients (patient_code, full_name, gender, age_years, hospital_id, consultant_name, blood_group, diagnosis, contact_phone, status, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?)",
                    [$patCode, $patientName, $patientGender, $patientAge, $hospitalId, $doctorName, $patientBg, $diagnosis, $patientPhone, $uid]
                );
                audit_log('PATIENT_CREATED', 'patients', $patientId, $patCode);
            }
        }

        // Auto-create & fulfill request for clean traceability (records Cross Match option)
        $reqCode = next_document_number('request');
        $qty = count($selectedUnits);
        $xmLabel = $crossmatchMode === 'without' ? 'Without Cross Match' : 'Cross Match Compatible';
        $reqId = db_insert(
            "INSERT INTO blood_requests (request_code, request_datetime, hospital_id, patient_id, blood_group, component_id, units_requested, units_fulfilled, required_datetime, priority, doctor_name, clinical_indication, special_requirements, requested_by_name, approval_status, status, approved_by, approved_at, remarks, created_by)
             VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, NOW(), 'Routine', ?, ?, ?, ?, 'Approved', 'Fulfilled', ?, NOW(), ?, ?)",
            [$reqCode, $hospitalId, $patientId, $patientBg, $firstCompId, $qty, $qty, $doctorName, ($patientMode === 'bulk_sale' ? 'Direct Bulk Sale' : 'Direct Patient Issue'), $xmLabel, $receiverName, $uid, $notes, $uid]
        );

        // Issue & subtract from Available Stock
        $issueCode = next_document_number('issue');
        $voucherNo = next_document_number('voucher');
        $receiverPhone = trim((string)($_POST['receiver_phone'] ?? ''));
        $issueId = db_insert(
            "INSERT INTO blood_issues (issue_code, voucher_number, request_id, patient_id, hospital_id, issue_datetime, issued_by, received_by, receiver_id_no, transport_details, status, notes)
             VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, 'Insulated Cold Box (2-6C)', 'Issued', ?)",
            [$issueCode, $voucherNo, $reqId, $patientId, $hospitalId, $uid, $receiverName, ($receiverPhone !== '' ? $receiverPhone : null), $notes]
        );

        $xmHours = max(1, (int)setting('crossmatch_validity_hours', 72));
        foreach ($selectedUnits as $u) {
            $uBg = $u['confirmed_blood_group'] ?: $u['initial_blood_group'];
            $xmId = null;
            if ($crossmatchMode === 'compatible') {
                $xmCode = next_document_number('crossmatch');
                $validUntil = date('Y-m-d H:i:s', time() + ($xmHours * 3600));
                $xmId = db_insert(
                    "INSERT INTO crossmatch_records (crossmatch_code, request_id, patient_id, blood_unit_id, donor_blood_group, patient_blood_group, test_method, test_datetime, valid_until, technician_id, result, reviewer_id, approved_by, approved_at, is_valid, remarks)
                     VALUES (?, ?, ?, ?, ?, ?, 'Cross Match Compatible', NOW(), ?, ?, 'Compatible', ?, ?, NOW(), 1, 'Recorded during Quick Issue')",
                    [$xmCode, $reqId, $patientId, (int)$u['id'], $uBg, $patientBg, $validUntil, $uid, $uid, $uid]
                );
            }

            db_insert(
                "INSERT INTO blood_issue_items (issue_id, blood_unit_id, crossmatch_id, component_id, blood_group, unit_barcode, quantity, expiry_date)
                 VALUES (?, ?, ?, ?, ?, ?, 1, ?)",
                [$issueId, (int)$u['id'], $xmId, (int)$u['component_id'], $uBg, $u['barcode'], $u['expiry_date']]
            );
            db_exec(
                "UPDATE blood_units SET inventory_status = 'Issued', is_reserved = 0, reserved_for_request_id = NULL WHERE id = ?",
                [(int)$u['id']],
                'i'
            );
            record_inventory_movement([
                'blood_unit_id' => (int)$u['id'],
                'from_status' => 'Available',
                'to_status' => 'Issued',
                'from_location_id' => $u['storage_location_id'],
                'to_location_id' => null,
                'transaction_type' => 'Issue',
                'reference_type' => 'blood_issue',
                'reference_id' => $issueId,
                'reference_code' => $issueCode,
                'reason' => ($patientMode === 'bulk_sale' ? 'Direct sale' : 'Issued') . " to {$patientName} ({$xmLabel})",
            ]);
        }

        // Create Invoice & Payment Receipt (handle Due & custom total cleanly)
        $calcNet = max(0, $subtotal - $discount);
        $customTotalRaw = trim((string)($_POST['custom_total_amount'] ?? ''));
        $netTotal = ($customTotalRaw !== '' && is_numeric($customTotalRaw)) ? max(0, (float)$customTotalRaw) : $calcNet;
        $invSubtotal = ($netTotal > $subtotal) ? $netTotal : $subtotal;
        $invDiscount = ($netTotal < $invSubtotal) ? round($invSubtotal - $netTotal, 2) : 0.0;
        $isDueMode = (stripos($paymentMethod, 'Due') !== false);
        $actualPaid = $isDueMode ? 0.0 : min($netTotal, $paidAmount);
        $balance = max(0, $netTotal - $actualPaid);
        $invStatus = $balance <= 0.009 ? 'Paid' : ($actualPaid > 0 ? 'Partially Paid' : 'Unpaid');
        $invNotes = trim(($isDueMode ? '[Payment: Due] ' : "[Payment: {$paymentMethod}] ") . $notes);

        $invNo = next_document_number('invoice');
        $invId = db_insert(
            "INSERT INTO invoices (invoice_number, invoice_date, hospital_id, patient_id, request_id, issue_id, subtotal, discount_amount, tax_amount, total_amount, paid_amount, balance_amount, status, notes, created_by)
             VALUES (?, CURDATE(), ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)",
            [$invNo, $hospitalId, $patientId, $reqId, $issueId, $invSubtotal, $invDiscount, $netTotal, $actualPaid, $balance, $invStatus, $invNotes, $uid]
        );
        foreach ($selectedUnits as $u) {
            $method = bbms_unit_screening_method((int)$u['id']);
            $uBg = $u['confirmed_blood_group'] ?: $u['initial_blood_group'];
            $dispBag = bbms_display_bag_no($u['barcode']);
            $bagDescPart = $dispBag !== '' ? " - Bag {$dispBag}" : " - No Bag #";
            db_insert(
                "INSERT INTO invoice_items (invoice_id, item_type, description, blood_unit_id, quantity, unit_price, line_total)
                 VALUES (?, 'Blood Unit', ?, ?, 1, ?, ?)",
                [$invId, "{$u['comp_name']} ({$uBg}){$bagDescPart} [{$method}]", (int)$u['id'], $u['_sale_price'], $u['_sale_price']]
            );
        }
        if ($actualPaid > 0) {
            $rcptNo = next_document_number('receipt');
            db_insert(
                "INSERT INTO payments (receipt_number, invoice_id, hospital_id, payment_date, payment_method, amount, payment_type, notes, received_by, status)
                 VALUES (?, ?, ?, CURDATE(), ?, ?, 'Invoice Payment', ?, ?, 'Completed')",
                [$rcptNo, $invId, $hospitalId, $paymentMethod, $actualPaid, "Payment for {$issueCode}", $uid]
            );
        }

        audit_log('QUICK_ISSUE_COMPLETED', 'blood_issues', $issueId, $issueCode, null, ['units' => $qty, 'total' => $netTotal, 'paid' => $actualPaid, 'due' => $balance, 'crossmatch' => $xmLabel]);
        db_commit();
        $dueText = $balance > 0 ? ' | Due Balance: ' . format_money($balance) : '';
        set_flash('success', "Issued {$qty} blood bag(s) ({$issueCode}, {$xmLabel})! Stock updated (-{$qty}){$dueText}.");
        $submitAction = $_POST['submit_action'] ?? 'issue_only';
        if ($submitAction === 'issue_bill') {
            redirect('pages/issue_bill.php?id=' . $issueId);
        } elseif ($submitAction === 'issue_report') {
            redirect('pages/issue_report.php?id=' . $issueId);
        }
        redirect('pages/quick_issue.php?issued_id=' . $issueId);
    } catch (Throwable $e) {
        db_rollback();
        set_flash('danger', $e->getMessage());
        redirect('pages/quick_issue.php');
    }
}

$availableUnits = db_fetch_all(
    "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.expiry_date, bu.volume_ml,
            bc.short_code AS comp_code, bc.name AS comp_name, bc.default_price
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0 AND bu.inventory_status = 'Available' AND bu.testing_status = 'Approved'
       AND bu.is_quarantined = 0 AND bu.expiry_date >= CURDATE()
     ORDER BY bu.expiry_date ASC, bu.id ASC"
);
foreach ($availableUnits as &$au) {
    $au['_method'] = bbms_unit_screening_method((int)$au['id']);
    $au['_price'] = bbms_calculate_unit_sale_price($au);
    $au['_bg'] = $au['confirmed_blood_group'] ?: $au['initial_blood_group'];
}
unset($au);

$patients = db_fetch_all(
    "SELECT p.id, p.patient_code, p.full_name, p.blood_group, p.contact_phone, p.age_years, p.gender,
            p.hospital_id, COALESCE(h.hospital_name, '') AS hospital_name,
            COALESCE((SELECT SUM(inv.balance_amount) FROM invoices inv WHERE inv.patient_id = p.id AND inv.is_deleted = 0 AND inv.status IN ('Unpaid','Partially Paid')), 0) AS due_balance
     FROM patients p
     LEFT JOIN hospitals h ON h.id = p.hospital_id
     WHERE p.is_deleted = 0 AND COALESCE(p.diagnosis, '') != 'Hospital Account'
     ORDER BY p.id DESC LIMIT 200"
);
$hospitals = db_fetch_all(
    "SELECT h.id, h.hospital_code, h.hospital_name, h.contact_phone,
            COALESCE((SELECT SUM(inv.balance_amount) FROM invoices inv WHERE inv.hospital_id = h.id AND inv.is_deleted = 0 AND inv.status IN ('Unpaid','Partially Paid')), 0) AS due_balance
     FROM hospitals h
     WHERE h.is_deleted = 0 AND h.status = 'Active'
     ORDER BY h.hospital_name ASC"
);
$initMode = in_array($_GET['mode'] ?? '', ['new', 'existing', 'bulk_sale'], true) ? $_GET['mode'] : 'new';
$preselectParty = trim((string)($_GET['party'] ?? ''));
$openAddParty = !empty($_GET['add_party']);
$recentIssues = db_fetch_all(
    "SELECT bi.id, bi.issue_code, bi.voucher_number, bi.issue_datetime, bi.received_by, p.full_name AS patient_name,
            (SELECT COUNT(*) FROM blood_issue_items bii WHERE bii.issue_id = bi.id) AS qty,
            (SELECT total_amount FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 LIMIT 1) AS total_amount,
            (SELECT balance_amount FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 LIMIT 1) AS balance_amount
     FROM blood_issues bi
     INNER JOIN patients p ON p.id = bi.patient_id
     WHERE bi.status != 'Voided'
     ORDER BY bi.id DESC LIMIT 10"
);

$page_title = 'Issue / Sell Blood (Patient Entry & Stock Out)';
$page_subtitle = 'پیشنٹ انٹری اور بلڈ سیل — Enter patient or buyer, pick 1 or multiple bags, deduct stock, and print Report + Consent Form';
$breadcrumbs = [['label' => 'Issue / Sell Blood']];
include __DIR__ . '/../includes/layout_start.php';
?>

<?php $justIssuedId = (int)($_GET['issued_id'] ?? 0); ?>
<?php if ($justIssuedId > 0): ?>
<div class="alert alert-success d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div><i class="bi bi-check-circle-fill me-2"></i><strong>Blood Bag Issued Successfully!</strong> Stock deducted and payment/due recorded.</div>
    <div class="d-flex gap-2">
        <a href="<?= e(url('pages/issue_bill.php?id=' . $justIssuedId)) ?>" class="btn btn-sm btn-dark"><i class="bi bi-receipt me-1"></i>Print Bill</a>
        <a href="<?= e(url('pages/issue_report.php?id=' . $justIssuedId)) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-file-earmark-medical me-1"></i>Print Cross Match Report</a>
    </div>
</div>
<?php endif; ?>

<form method="post" id="quickAddPartyForm" class="d-none">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="quick_add_party">
</form>

<form method="post" id="quickIssueForm">
    <?= csrf_field() ?>
    <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('quick_issue')) ?>">

    <div class="row g-3">
        <!-- LEFT COLUMN: 1. Patient / Buyer Details + 2. Select Available Blood Bags (underneath Option 1) -->
        <div class="col-lg-7">
            <!-- OPTION 1 -->
            <div class="bbms-card p-3 mb-3">
                <label class="form-label fw-bold small">1. Patient / Buyer Details (مریض یا خریدار)</label>
                <div class="btn-group w-100 mb-3" role="group">
                    <input type="radio" class="btn-check" name="patient_mode" id="pmNew" value="new" <?= $initMode === 'new' ? 'checked' : '' ?>>
                    <label class="btn btn-sm btn-outline-danger" for="pmNew">New Patient</label>
                    <input type="radio" class="btn-check" name="patient_mode" id="pmExisting" value="existing" <?= $initMode === 'existing' ? 'checked' : '' ?>>
                    <label class="btn btn-sm btn-outline-primary" for="pmExisting">Regular Party / Existing (کھاتہ)</label>
                    <input type="radio" class="btn-check" name="patient_mode" id="pmBulk" value="bulk_sale" <?= $initMode === 'bulk_sale' ? 'checked' : '' ?>>
                    <label class="btn btn-sm btn-outline-dark" for="pmBulk">Direct / Bulk Sale</label>
                </div>

                <div id="newPatFields" class="row g-2">
                    <div class="col-12">
                        <label class="form-label small fw-semibold" id="lblPatName">Patient Full Name *</label>
                        <input type="text" name="new_patient_name" class="form-control form-control-sm" placeholder="Name">
                    </div>
                    <div class="col-md-4" id="newPatAgeWrap">
                        <label class="form-label small fw-semibold">Age</label>
                        <input type="number" name="new_patient_age" class="form-control form-control-sm" value="32" min="0" max="120">
                    </div>
                    <div class="col-md-4" id="newPatGenderWrap">
                        <label class="form-label small fw-semibold">Gender</label>
                        <select name="new_patient_gender" class="form-select form-select-sm">
                            <option value="Male">Male</option><option value="Female">Female</option><option value="Other">Other</option>
                        </select>
                    </div>
                    <div class="col-md-4" id="newPatBgWrap">
                        <label class="form-label small fw-semibold">Blood Group</label>
                        <select name="new_patient_blood_group" id="newPatBg" class="form-select form-select-sm">
                            <option value="">Auto / Any</option>
                            <?php foreach ($bloodGroups as $bg): ?><option value="<?= e($bg) ?>"><?= e(format_blood_group($bg)) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="link_existing_khata" id="chkLinkKhata" value="1" checked>
                            <label class="form-check-label small text-primary fw-semibold" for="chkLinkKhata">
                                Link to existing Khata if same Party/Phone already exists (پرانے کھاتے میں جوڑیں)
                            </label>
                        </div>
                    </div>
                </div>

                <div id="existingPatFields" class="d-none">
                    <div class="mb-2">
                        <button type="button" class="btn btn-sm btn-primary w-100 fw-semibold" id="btnToggleQuickParty">
                            <i class="bi bi-plus-circle me-1"></i>Add New Hospital / Party
                        </button>
                    </div>

                    <div id="quickAddPartyBox" class="border border-primary rounded p-2 mb-2 bg-primary-subtle <?= $openAddParty ? '' : 'd-none' ?>">
                        <div class="small fw-bold text-primary mb-2"><i class="bi bi-hospital me-1"></i>Quick Add Hospital / Regular Party (نیا ہسپتال / مستقل پارٹی — کھاتہ)</div>
                        <div class="row g-2 align-items-end">
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold mb-1">Hospital / Party Name *</label>
                                <input type="text" form="quickAddPartyForm" name="quick_party_name" id="quickPartyName" class="form-control form-control-sm" placeholder="e.g. City Hospital / Dr. Ali">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold mb-1">Phone Number</label>
                                <input type="text" form="quickAddPartyForm" name="quick_party_phone" class="form-control form-control-sm" placeholder="0300-1234567">
                            </div>
                            <div class="col-md-3 d-flex gap-1">
                                <button type="submit" form="quickAddPartyForm" class="btn btn-sm btn-primary w-100 fw-semibold">Save &amp; Select</button>
                            </div>
                        </div>
                    </div>

                    <input type="text" class="form-control form-control-sm mb-2" placeholder="Search by Name, Phone, or Code..." data-filter-select="qiExistingPat">

                    <select name="existing_patient_id" id="qiExistingPat" class="form-select form-select-sm">
                        <option value="">-- Select Hospital / Regular Party / Existing Patient --</option>
                        <optgroup label="Hospitals / Regular Parties (ہسپتال / پارٹیز)">
                        <?php foreach ($hospitals as $hp):
                            if ($hp['hospital_name'] === 'Walk-In / Direct Counter') continue;
                            $hpDue = (float)($hp['due_balance'] ?? 0);
                            $hpVal = 'H:' . (int)$hp['id'];
                            $hpPhone = ($hp['contact_phone'] && $hp['contact_phone'] !== '—' && $hp['contact_phone'] !== '0000-0000000') ? $hp['contact_phone'] : '';
                        ?>
                        <option value="<?= e($hpVal) ?>"
                                <?= $preselectParty === $hpVal ? 'selected' : '' ?>
                                data-type="hospital"
                                data-bg=""
                                data-hosp="<?= (int)$hp['id'] ?>"
                                data-due="<?= e(number_format($hpDue, 2, '.', '')) ?>"
                                data-code="<?= e($hp['hospital_code']) ?>"
                                data-khata="<?= e(url('pages/party_ledger.php?mode=hospital&key=' . (int)$hp['id'])) ?>">
                            [Hospital] <?= e($hp['hospital_name']) ?> [<?= e($hp['hospital_code']) ?>]<?= $hpPhone ? ' — ' . e($hpPhone) : '' ?><?= $hpDue > 0 ? ' [Due: PKR ' . number_format($hpDue, 0) . ']' : '' ?>
                        </option>
                        <?php endforeach; ?>
                        </optgroup>
                        <optgroup label="Existing Patients / Individual Buyers">
                        <?php foreach ($patients as $pt):
                            $ptDue = (float)($pt['due_balance'] ?? 0);
                            $ptKey = bbms_party_key_from_row((string)$pt['full_name'], $pt['contact_phone'] ?? '', (int)($pt['hospital_id'] ?? 0));
                            $ptVal = 'P:' . (int)$pt['id'];
                        ?>
                        <option value="<?= e($ptVal) ?>"
                                <?= $preselectParty === $ptVal ? 'selected' : '' ?>
                                data-type="patient"
                                data-bg="<?= e($pt['blood_group']) ?>"
                                data-hosp="<?= (int)($pt['hospital_id'] ?? 0) ?>"
                                data-due="<?= e(number_format($ptDue, 2, '.', '')) ?>"
                                data-code="<?= e($pt['patient_code']) ?>"
                                data-khata="<?= e(url('pages/party_ledger.php?mode=buyer&key=' . urlencode($ptKey))) ?>">
                            <?= e($pt['full_name']) ?> [<?= e($pt['patient_code']) ?>] (<?= e(format_blood_group($pt['blood_group'])) ?>)<?= $pt['contact_phone'] ? ' — ' . e($pt['contact_phone']) : '' ?><?= $pt['hospital_name'] ? ' • ' . e($pt['hospital_name']) : '' ?><?= $ptDue > 0 ? ' [Due: PKR ' . number_format($ptDue, 0) . ']' : '' ?>
                        </option>
                        <?php endforeach; ?>
                        </optgroup>
                    </select>
                    <div id="qiPartyKhataBanner" class="alert alert-info py-2 px-3 small mt-2 mb-0 d-none d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <i class="bi bi-journal-text me-1"></i>
                            <strong>Khata Code:</strong> <code id="qiKhataCode"></code> &bull;
                            <strong>Previous Due (سابقہ بقایا):</strong> <span id="qiKhataDue" class="fw-bold text-primary"></span>
                        </div>
                        <a href="#" id="qiKhataLink" target="_blank" class="btn btn-sm btn-primary py-0 px-2">View Khata / Collect</a>
                    </div>
                </div>

                <hr class="my-3">
                <div class="row g-2">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Hospital / Party Account (ہسپتال / پارٹی)</label>
                        <select name="hospital_id" id="qiHospitalSelect" class="form-select form-select-sm mb-1">
                            <option value="0">Walk-In / Direct Counter</option>
                            <option value="__custom__">+ Type Custom Hospital / Party Name (خود نام لکھیں)</option>
                            <?php foreach ($hospitals as $hp):
                                $hpDue = (float)($hp['due_balance'] ?? 0);
                            ?><option value="<?= (int)$hp['id'] ?>"><?= e($hp['hospital_name']) ?> [<?= e($hp['hospital_code']) ?>]<?= $hpDue > 0 ? ' (Due: PKR ' . number_format($hpDue, 0) . ')' : '' ?></option><?php endforeach; ?>
                        </select>
                        <input type="text" name="custom_hospital_name" id="qiCustomHospital" class="form-control form-control-sm" placeholder="Or type hospital name directly (ہسپتال کا نام)">
                    </div>
                    <div class="col-md-6" id="qiDoctorWrap">
                        <label class="form-label small fw-semibold">Doctor / Attendant</label>
                        <input type="text" name="doctor_name" class="form-control form-control-sm" value="Attending Physician">
                    </div>
                    <div class="col-md-6" id="newPatDiagWrap">
                        <label class="form-label small fw-semibold">Diagnosis / Sale Note</label>
                        <input type="text" name="new_diagnosis" class="form-control form-control-sm" placeholder="e.g. Surgery / Anemia / Direct Sale">
                    </div>
                    <div class="col-md-6" id="qiRemarksWrap">
                        <label class="form-label small fw-semibold">Remarks</label>
                        <input type="text" name="notes" class="form-control form-control-sm" placeholder="Optional note">
                    </div>
                </div>
            </div>

            <!-- OPTION 2 (Moved directly underneath Option 1) -->
            <div class="bbms-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                    <label class="fw-bold small mb-0">2. Select Available Blood Bag(s) to Issue / Sell (<?= count($availableUnits) ?> Ready)</label>
                    <div class="d-flex gap-1">
                        <select id="filterBagBg" class="form-select form-select-sm" style="width:120px;">
                            <option value="">All Groups</option>
                            <?php foreach ($bloodGroups as $bg): ?><option value="<?= e($bg) ?>"><?= e(format_blood_group($bg)) ?></option><?php endforeach; ?>
                            <option value="FFP">FFP</option>
                        </select>
                        <input type="text" id="filterBagTxt" class="form-control form-control-sm" style="width:150px;" placeholder="Bag # / Comp...">
                    </div>
                </div>
                <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                    <table class="table table-sm table-hover align-middle mb-0 small" id="availBagsTable">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th style="width:32px;">Pick</th>
                                <th>Bag #</th>
                                <th>Group</th>
                                <th>Component</th>
                                <th>Screening</th>
                                <th>Expiry</th>
                                <th class="text-end">Rate</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($availableUnits as $au): $dispBag = bbms_display_bag_no($au['barcode']); ?>
                            <tr class="bag-row" data-bg="<?= e($au['_bg']) ?>" data-search="<?= e(strtolower(($dispBag !== '' ? $dispBag : 'no bag') . ' ' . $au['_bg'] . ' ' . format_blood_group($au['_bg']) . ' ' . $au['comp_code'] . ' ' . $au['_method'])) ?>">
                                <td>
                                    <input type="checkbox" class="form-check-input bag-chk" name="unit_ids[]" value="<?= (int)$au['id'] ?>" data-price="<?= e($au['_price']) ?>">
                                </td>
                                <td><?= $dispBag !== '' ? '<code>' . e($dispBag) . '</code>' : '<span class="text-muted">—</span>' ?></td>
                                <td><?= blood_group_badge($au['_bg']) ?></td>
                                <td><?= e($au['comp_code']) ?> <span class="text-muted">(<?= (int)$au['volume_ml'] ?>mL)</span></td>
                                <td><span class="badge bg-light text-dark border"><?= e($au['_method']) ?></span></td>
                                <td><?= e(format_date($au['expiry_date'])) ?></td>
                                <td class="text-end fw-semibold"><?= number_format($au['_price'], 0) ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($availableUnits)): ?>
                            <tr><td colspan="7" class="text-center text-muted py-4">No available blood bags in stock. Donate or buy stock first.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Cross Match Option & Receiver Details inside/below Option 2 -->
                <div class="border-top mt-3 pt-3">
                    <label class="form-label fw-bold small mb-2">Cross Match Option (کراس میچ)</label>
                    <div class="btn-group w-100 mb-3" role="group">
                        <input type="radio" class="btn-check" name="crossmatch_mode" id="xmCompat" value="compatible" checked>
                        <label class="btn btn-sm btn-outline-success fw-semibold" for="xmCompat">
                            <i class="bi bi-check2-circle me-1"></i>Cross Match Compatible
                        </label>
                        <input type="radio" class="btn-check" name="crossmatch_mode" id="xmWithout" value="without">
                        <label class="btn btn-sm btn-outline-warning fw-semibold text-dark" for="xmWithout">
                            <i class="bi bi-exclamation-circle me-1"></i>Without Cross Match
                        </label>
                    </div>
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold mb-1">Received By (Name)</label>
                            <input type="text" name="received_by" class="form-control form-control-sm" placeholder="Receiver full name (blank = patient/party)">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold mb-1">Receiver Phone</label>
                            <input type="text" name="receiver_phone" class="form-control form-control-sm" placeholder="0300-...">
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- RIGHT COLUMN: 3. Billing Summary (Moved to Option 2's place) + Recent Issues -->
        <div class="col-lg-5">
            <!-- OPTION 3 -->
            <div class="bbms-card p-3 mb-3">
                <div class="fw-bold small mb-2">3. Billing Summary (ریٹس کے مطابق بل)</div>
                <div class="d-flex justify-content-between small mb-1"><span>Selected Bags:</span><strong id="sumCount">0</strong></div>
                <div class="d-flex justify-content-between small mb-2"><span>Subtotal:</span><strong id="sumSubtotal">0.00</strong></div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small mb-0">Discount</label>
                        <input type="number" step="0.01" min="0" name="discount_amount" id="inDiscount" class="form-control form-control-sm" value="0">
                    </div>
                    <div class="col-6">
                        <label class="form-label small mb-0">Payment Method</label>
                        <select name="payment_method" id="inPayMethod" class="form-select form-select-sm">
                            <?php foreach ($paymentMethods as $pm):
                                $pmLabel = $pm['item_label'];
                                $pmText = (strcasecmp($pmLabel, 'Due') === 0) ? 'Due — Receivable (رقم لینی ہے)' : $pmLabel;
                            ?><option value="<?= e($pmLabel) ?>"><?= e($pmText) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="d-flex justify-content-between align-items-center border-top pt-2 mb-2">
                    <span class="fw-bold">Net / Bill Total (<?= e(setting('currency_symbol', 'PKR')) ?>):</span>
                    <input type="number" step="0.01" min="0" name="custom_total_amount" id="sumNet" class="form-control form-control-sm fw-bold text-end" style="width:130px;font-size:1.05rem;" value="0.00">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1">Paid Amount</label>
                        <input type="number" step="0.01" min="0" name="paid_amount" id="inPaid" class="form-control form-control-sm fw-bold" value="0">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1 text-danger">Due / Balance</label>
                        <input type="text" id="sumDue" class="form-control form-control-sm fw-bold text-danger bg-light" value="0.00" readonly>
                    </div>
                </div>
                <div class="d-grid gap-2">
                    <div class="row g-2">
                        <div class="col-6">
                            <button type="submit" name="submit_action" value="issue_only" class="btn btn-blood w-100 fw-semibold py-2">
                                <i class="bi bi-check2-circle me-1"></i>Issue Blood Bag
                            </button>
                        </div>
                        <div class="col-6">
                            <button type="submit" name="submit_action" value="issue_bill" class="btn btn-dark w-100 fw-semibold py-2">
                                <i class="bi bi-receipt me-1"></i>Issue &amp; Print Bill
                            </button>
                        </div>
                    </div>
                    <button type="submit" name="submit_action" value="issue_report" class="btn btn-outline-secondary btn-sm w-100">
                        <i class="bi bi-file-earmark-medical me-1"></i>Issue &amp; Print Cross Match Report + Consent
                    </button>
                </div>
            </div>

            <div class="bbms-card p-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold small"><i class="bi bi-clock-history me-1"></i>Recent Issues / Sales</span>
                    <a href="<?= e(url('pages/simple_reports.php?tab=due')) ?>" class="btn btn-sm btn-outline-warning text-dark py-0 px-2" style="font-size:0.75rem;">View Due Records</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 small">
                        <thead><tr><th>Issue #</th><th>Patient / Buyer</th><th>Bags</th><th>Bill / Due</th><th>Print</th></tr></thead>
                        <tbody>
                            <?php foreach ($recentIssues as $ri): ?>
                            <tr>
                                <td><code><?= e($ri['issue_code']) ?></code><div class="text-muted" style="font-size:0.7rem;"><?= e(format_date($ri['issue_datetime'])) ?></div></td>
                                <td><?= e($ri['patient_name']) ?></td>
                                <td><span class="badge bg-primary-subtle text-primary"><?= (int)$ri['qty'] ?></span></td>
                                <td>
                                    <?= format_money($ri['total_amount'] ?? 0) ?>
                                    <?php if ((float)($ri['balance_amount'] ?? 0) > 0): ?>
                                    <div><span class="badge bg-primary-subtle text-primary border border-primary-subtle">Receivable Due: <?= number_format((float)$ri['balance_amount'], 0) ?></span></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="d-flex gap-1">
                                        <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$ri['id'])) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" title="Print Bill"><i class="bi bi-receipt"></i></a>
                                        <a href="<?= e(url('pages/issue_report.php?id=' . (int)$ri['id'])) ?>" class="btn btn-sm btn-outline-danger py-0 px-2" title="Print Cross Match Report"><i class="bi bi-printer"></i></a>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($recentIssues)): ?><tr><td colspan="5" class="text-center text-muted py-3">No blood issues recorded yet.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</form>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const pmNew = document.getElementById("pmNew");
    const pmEx = document.getElementById("pmExisting");
    const pmBulk = document.getElementById("pmBulk");
    const newBox = document.getElementById("newPatFields");
    const exBox = document.getElementById("existingPatFields");
    const lblName = document.getElementById("lblPatName");
    const newBgWrap = document.getElementById("newPatBgWrap");
    const newGenderWrap = document.getElementById("newPatGenderWrap");
    const newAgeWrap = document.getElementById("newPatAgeWrap");
    const newDiagWrap = document.getElementById("newPatDiagWrap");
    const doctorWrap = document.getElementById("qiDoctorWrap");
    function syncPatMode() {
        const isBulk = pmBulk.checked;
        const isEx = pmEx.checked;
        exBox.classList.toggle("d-none", !isEx);
        newBox.classList.toggle("d-none", isEx);
        lblName.textContent = isBulk ? "Buyer / Hospital / Person Name *" : "Patient Full Name *";
        [newBgWrap, newGenderWrap, newAgeWrap, doctorWrap].forEach(function(el){
            if (el) el.classList.toggle("d-none", isBulk);
        });
        if (newDiagWrap) {
            newDiagWrap.classList.toggle("d-none", isBulk || isEx);
        }
    }
    [pmNew, pmEx, pmBulk].forEach(el => el.addEventListener("change", syncPatMode));
    syncPatMode();

    const btnToggleQuickParty = document.getElementById("btnToggleQuickParty");
    const quickAddPartyBox = document.getElementById("quickAddPartyBox");
    const quickPartyName = document.getElementById("quickPartyName");
    if (btnToggleQuickParty && quickAddPartyBox) {
        btnToggleQuickParty.addEventListener("click", function(){
            const willOpen = quickAddPartyBox.classList.contains("d-none");
            quickAddPartyBox.classList.toggle("d-none");
            if (willOpen && quickPartyName) quickPartyName.focus();
        });
    }

    // Hospital custom name UX helper
    const hospSel = document.getElementById("qiHospitalSelect");
    const hospCustom = document.getElementById("qiCustomHospital");
    hospSel.addEventListener("change", function(){
        if (this.value === "__custom__") {
            hospCustom.focus();
            hospCustom.classList.add("border-primary");
        } else {
            hospCustom.classList.remove("border-primary");
            if (this.value !== "0") hospCustom.value = "";
        }
    });
    hospCustom.addEventListener("input", function(){
        if (this.value.trim() !== "") {
            hospSel.value = "__custom__";
        }
    });

    const bgFilter = document.getElementById("filterBagBg");
    const txtFilter = document.getElementById("filterBagTxt");
    function filterBags() {
        const bg = bgFilter.value;
        const q = txtFilter.value.trim().toLowerCase();
        document.querySelectorAll("#availBagsTable tr.bag-row").forEach(function(tr){
            const okBg = !bg || tr.getAttribute("data-bg") === bg;
            const okTxt = !q || tr.getAttribute("data-search").indexOf(q) !== -1;
            tr.style.display = (okBg && okTxt) ? "" : "none";
        });
    }
    bgFilter.addEventListener("change", filterBags);
    txtFilter.addEventListener("input", filterBags);

    document.getElementById("newPatBg").addEventListener("change", function(){
        if (this.value) { bgFilter.value = this.value; filterBags(); }
    });
    const existingPatSel = document.getElementById("qiExistingPat");
    existingPatSel.addEventListener("change", function(){
        const opt = this.options[this.selectedIndex];
        const pType = opt ? (opt.getAttribute("data-type") || "") : "";
        const bg = opt ? (opt.getAttribute("data-bg") || "") : "";
        if (pType === "hospital") {
            bgFilter.value = "";
            filterBags();
        } else if (bg) {
            bgFilter.value = bg;
            filterBags();
        }
        const hospId = opt ? (opt.getAttribute("data-hosp") || "") : "";
        if (hospId && parseInt(hospId, 10) > 0 && hospSel) {
            hospSel.value = hospId;
            hospCustom.value = "";
            hospCustom.classList.remove("border-primary");
        }
        const banner = document.getElementById("qiPartyKhataBanner");
        if (banner && opt && opt.value) {
            document.getElementById("qiKhataCode").textContent = opt.getAttribute("data-code") || "";
            const dueVal = parseFloat(opt.getAttribute("data-due") || "0");
            document.getElementById("qiKhataDue").textContent = "PKR " + dueVal.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
            document.getElementById("qiKhataLink").href = opt.getAttribute("data-khata") || "#";
            banner.classList.remove("d-none");
        } else if (banner) {
            banner.classList.add("d-none");
        }
    });
    if (existingPatSel.value) {
        existingPatSel.dispatchEvent(new Event("change"));
    }

    const discEl = document.getElementById("inDiscount");
    const netEl = document.getElementById("sumNet");
    const paidEl = document.getElementById("inPaid");
    const dueEl = document.getElementById("sumDue");
    const payMethodEl = document.getElementById("inPayMethod");
    let paidEdited = false;
    let netEdited = false;
    paidEl.addEventListener("input", function(){ paidEdited = true; updateDue(); });
    netEl.addEventListener("input", function(){
        netEdited = true;
        const net = Math.max(0, parseFloat(netEl.value || "0"));
        const isDue = payMethodEl.value.toLowerCase().indexOf("due") !== -1;
        if (isDue) {
            paidEl.value = "0.00";
        } else if (!paidEdited) {
            paidEl.value = net.toFixed(2);
        }
        updateDue();
    });

    function updateDue() {
        const net = Math.max(0, parseFloat(netEl.value || "0"));
        const paid = Math.max(0, Math.min(net, parseFloat(paidEl.value || "0")));
        dueEl.value = Math.max(0, net - paid).toFixed(2);
    }

    function recalcTotals() {
        let count = 0, sub = 0;
        document.querySelectorAll(".bag-chk:checked").forEach(function(cb){
            count++;
            sub += parseFloat(cb.getAttribute("data-price") || "0");
        });
        const disc = Math.max(0, parseFloat(discEl.value || "0"));
        const calcNet = Math.max(0, sub - disc);
        document.getElementById("sumCount").textContent = count;
        document.getElementById("sumSubtotal").textContent = sub.toFixed(2);
        if (!netEdited) {
            netEl.value = calcNet.toFixed(2);
        }
        const net = Math.max(0, parseFloat(netEl.value || "0"));
        const isDue = payMethodEl.value.toLowerCase().indexOf("due") !== -1;
        if (isDue) {
            paidEl.value = "0.00";
            paidEl.readOnly = true;
        } else {
            paidEl.readOnly = false;
            if (!paidEdited) {
                paidEl.value = net.toFixed(2);
            }
        }
        updateDue();
    }

    payMethodEl.addEventListener("change", function(){
        paidEdited = false;
        recalcTotals();
    });
    document.getElementById("availBagsTable").addEventListener("change", function(e){
        if (e.target.classList.contains("bag-chk")) { netEdited = false; recalcTotals(); }
    });
    discEl.addEventListener("input", function(){ netEdited = false; recalcTotals(); });

    // Allow clicking row to toggle checkbox
    document.getElementById("availBagsTable").addEventListener("click", function(e){
        const tr = e.target.closest("tr.bag-row");
        if (!tr || e.target.tagName === "INPUT") return;
        const cb = tr.querySelector(".bag-chk");
        if (cb) { cb.checked = !cb.checked; netEdited = false; recalcTotals(); }
    });
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
