<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('donations.create');

bbms_simple_defaults_ensure();
$bloodGroups = get_blood_groups();
$components = db_fetch_all("SELECT * FROM blood_components WHERE is_deleted = 0 AND is_active = 1 ORDER BY id ASC");
$methods = bbms_get_screening_methods();

// Preview next bag number without consuming sequence
$previewBagNo = preview_next_document_number('blood_bag');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $subToken = $_POST['sub_token'] ?? '';
    if (!consume_submission_token('quick_donate', $subToken)) {
        set_flash('warning', 'Duplicate submission prevented.');
        redirect('pages/quick_donate.php');
    }

    $donorMode = $_POST['donor_mode'] ?? 'new';
    $submitAction = $_POST['submit_action'] ?? 'donate';
    $isRegisterOnly = ($submitAction === 'register_only' || $donorMode === 'register_only');
    $donorId = (int)($_POST['existing_donor_id'] ?? 0);
    $compId = (int)($_POST['component_id'] ?? 0);
    $volume = max(50, (int)($_POST['volume_ml'] ?? 450));
    $customBagNo = trim((string)($_POST['bag_number'] ?? ''));
    $expDateInput = trim((string)($_POST['expiry_date'] ?? ''));
    $screeningMethod = ($_POST['screening_method'] ?? 'simple') === 'elisa' ? 'elisa' : 'simple';
    $screeningOutcome = ($_POST['screening_outcome'] ?? 'Non-Reactive') === 'Reactive' ? 'Reactive' : 'Non-Reactive';
    $weight = max(35, (float)($_POST['weight_kg'] ?? 65));
    $hb = max(6, (float)($_POST['hemoglobin_gdl'] ?? 13.5));
    $refPatientId = (int)($_POST['patient_id'] ?? 0);
    $refPatientNote = trim((string)($_POST['patient_ref_note'] ?? ''));

    db_begin();
    try {
        $uid = (int)current_user()['id'];

        if ($donorMode === 'new' || $donorMode === 'register_only') {
            require_perm('donors.create');
            $fullName = trim((string)($_POST['new_full_name'] ?? ''));
            $mobile = trim((string)($_POST['new_mobile'] ?? ''));
            $bg = trim((string)($_POST['new_blood_group'] ?? ''));
            $address = trim((string)($_POST['new_address'] ?? ''));
            $city = trim((string)($_POST['new_city'] ?? 'Local'));
            $gender = trim((string)($_POST['new_gender'] ?? 'Male'));
            $dobInput = trim((string)($_POST['new_dob'] ?? ''));
            $age = (int)($_POST['new_age'] ?? 26);
            $parsedDob = bbms_parse_date($dobInput);
            if ($parsedDob !== null) {
                $dob = $parsedDob;
            } else {
                $age = max(18, min(65, $age ?: 26));
                $dob = date('Y-m-d', strtotime("-{$age} years"));
            }

            if ($fullName === '' || $mobile === '' || !in_array($bg, $bloodGroups, true)) {
                throw new RuntimeException('Please enter Donor Name, Phone Number, and Blood Group.');
            }
            $dup = db_fetch_one("SELECT id, donor_code, full_name FROM donors WHERE is_deleted = 0 AND mobile = ?", [$mobile]);
            if ($dup) {
                throw new RuntimeException("Phone {$mobile} already exists under {$dup['donor_code']} ({$dup['full_name']}). Select Existing Donor instead.");
            }
            $donorCode = next_document_number('donor');
            $dTypeSave = $isRegisterOnly ? 'Grouping Only' : 'Voluntary';
            $dNotesSave = $isRegisterOnly ? 'Registered via Blood Grouping / Call-Later Registry (No bag collected)' : null;
            $donorId = db_insert(
                "INSERT INTO donors (donor_code, full_name, gender, dob, mobile, address, city, blood_group, blood_group_confirmed, donor_type, registration_date, status, contact_permission, whatsapp_opt_in, consent_signed, consent_date, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, CURDATE(), 'Active', 1, 1, 1, NOW(), ?, ?)",
                [$donorCode, $fullName, $gender, $dob, $mobile, ($address !== '' ? $address : $city), $city, $bg, $dTypeSave, $dNotesSave, $uid]
            );
            audit_log($isRegisterOnly ? 'DONOR_GROUPING_REGISTERED' : 'DONOR_CREATED', 'donors', $donorId, $donorCode);

            if ($isRegisterOnly) {
                db_commit();
                set_flash('success', "Donor {$fullName} ({$bg}) added to Donor List ({$donorCode}) for Grouping / Call-Later! No blood bag was added to stock.");
                redirect('pages/quick_donate.php?registered_id=' . $donorId);
            }
        } elseif ($isRegisterOnly) {
            throw new RuntimeException('Selected Existing Donor is already in the Donor List.');
        }

        $comp = db_fetch_one("SELECT * FROM blood_components WHERE id = ? AND is_deleted = 0", [$compId], 'i')
            ?: db_fetch_one("SELECT * FROM blood_components WHERE code = 'WB' AND is_deleted = 0 LIMIT 1");
        if (!$comp) {
            throw new RuntimeException('No active blood component configuration found.');
        }

        $donor = db_fetch_one("SELECT * FROM donors WHERE id = ? AND is_deleted = 0", [$donorId], 'i');
        if (!$donor) {
            throw new RuntimeException('Please select or enter a valid donor.');
        }
        if ($donor['status'] !== 'Active') {
            throw new RuntimeException("Donor {$donor['donor_code']} is currently {$donor['status']} and cannot donate.");
        }

        $patientAttachParts = [];
        if ($refPatientId > 0) {
            $refPat = db_fetch_one("SELECT patient_code, full_name FROM patients WHERE id = ? AND is_deleted = 0", [$refPatientId], 'i');
            if ($refPat) {
                $patientAttachParts[] = "Patient: {$refPat['full_name']} ({$refPat['patient_code']})";
            }
        }
        if ($refPatientNote !== '') {
            $patientAttachParts[] = $refPatientNote;
        }
        $patientAttachNote = implode(' | ', $patientAttachParts);

        // Auto-approved health check
        $scrId = db_insert(
            "INSERT INTO donor_screenings (donor_id, screening_date, bp_systolic, bp_diastolic, temperature_c, pulse_bpm, weight_kg, hemoglobin_gdl, questionnaire_json, eligibility_status, medical_officer_id, medical_officer_remarks, approved_by, approved_at, created_by)
             VALUES (?, NOW(), 120, 80, 36.7, 74, ?, ?, '{\"feeling_well\":true}', 'Eligible', ?, 'Straightforward Donation Auto-Check', ?, NOW(), ?)",
            [$donorId, $weight, $hb, $uid, $uid, $uid]
        );

        $donCode = next_document_number('donation');
        $donId = db_insert(
            "INSERT INTO donations (donation_code, donor_id, screening_id, donation_date, donation_time, donation_type, collection_location, collection_staff_id, medical_officer_id, status, reaction_recorded, notes, created_by)
             VALUES (?, ?, ?, CURDATE(), CURTIME(), ?, 'Main Donor Counter', ?, ?, 'Collected', 1, ?, ?)",
            [$donCode, $donorId, $scrId, $comp['name'], $uid, $uid, ($patientAttachNote !== '' ? $patientAttachNote : null), $uid]
        );

        $bagCode = $customBagNo !== '' ? $customBagNo : next_document_number('blood_bag');
        if ($customBagNo !== '') {
            $dupBag = db_fetch_val("SELECT id FROM blood_units WHERE barcode = ? OR unit_code = ? LIMIT 1", [$bagCode, $bagCode]);
            if ($dupBag) {
                throw new RuntimeException("Blood Bag Number '{$bagCode}' already exists in the system.");
            }
        }

        $shelfDays = (int)($comp['default_shelf_life_days'] ?? 35);
        $expDate = bbms_parse_date($expDateInput, date('Y-m-d', strtotime("+{$shelfDays} days")))
            ?: date('Y-m-d', strtotime("+{$shelfDays} days"));
        $mainLocId = bbms_get_main_available_location_id();
        $qr = json_encode(['unit' => $bagCode, 'don' => $donCode, 'bg' => $donor['blood_group'], 'exp' => $expDate, 'method' => $screeningMethod]);

        $unitId = db_insert(
            "INSERT INTO blood_units (unit_code, barcode, qr_data, donation_id, donor_id, component_id, is_component, collection_datetime, collection_staff_id, bag_type, anticoagulant_type, volume_ml, initial_blood_group, group_status, testing_status, processing_status, inventory_status, storage_location_id, expiry_date, is_quarantined, notes)
             VALUES (?, ?, ?, ?, ?, ?, 0, NOW(), ?, 'Single/Triple Bag', 'CPDA-1', ?, ?, 'Pending', 'Pending', 'Not Applicable', 'Testing Pending', ?, ?, 0, ?)",
            [$bagCode, $bagCode, $qr, $donId, $donorId, (int)$comp['id'], $uid, $volume, $donor['blood_group'], $mainLocId, $expDate, ($patientAttachNote !== '' ? $patientAttachNote : null)]
        );

        // Auto-apply selected screening method steps (Simple or ELISA) & move straight to Available Stock
        $appliedMethod = bbms_apply_unit_screening_steps($unitId, $bagCode, $donor['blood_group'], $screeningMethod, $screeningOutcome, $uid);

        $rctCode = next_document_number('reaction');
        db_insert(
            "INSERT INTO donor_reactions (reaction_code, donation_id, donor_id, reaction_time, symptoms, severity, intervention, staff_id, outcome)
             VALUES (?, ?, ?, NOW(), 'None', 'No reaction', 'Standard rest', ?, 'Completed')",
            [$rctCode, $donId, $donorId, $uid]
        );

        $finalStatus = $screeningOutcome === 'Non-Reactive' ? 'Available' : 'Quarantine';
        record_inventory_movement([
            'blood_unit_id' => $unitId,
            'from_status' => null,
            'to_status' => $finalStatus,
            'from_location_id' => null,
            'to_location_id' => $mainLocId,
            'transaction_type' => 'Collection',
            'reference_type' => 'donation',
            'reference_id' => $donId,
            'reference_code' => $donCode,
            'reason' => $appliedMethod['short'] . ' automated & ' . ($finalStatus === 'Available' ? 'added directly to stock' : 'quarantined (Reactive)'),
        ]);

        $intDays = $donor['gender'] === 'Female' ? (int)setting('donation_interval_female_days', 120) : (int)setting('donation_interval_male_days', 90);
        db_exec("UPDATE donors SET last_donation_date = CURDATE(), next_eligible_date = DATE_ADD(CURDATE(), INTERVAL ? DAY), total_donations = total_donations + 1 WHERE id = ?", [$intDays, $donorId], 'ii');

        audit_log('QUICK_DONATE_COMPLETED', 'donations', $donId, $donCode, null, ['donor' => $donor['donor_code'], 'bag' => $bagCode, 'method' => $screeningMethod, 'status' => $finalStatus]);
        db_commit();

        if ($finalStatus === 'Available') {
            set_flash('success', "Saved! Donor {$donor['full_name']} ({$donor['blood_group']}) & Bag #{$bagCode} screened via {$appliedMethod['short']} and ADDED (+1) to Available Stock.");
        } else {
            set_flash('warning', "Saved! Bag #{$bagCode} marked Reactive during {$appliedMethod['short']} and placed in Quarantine (not added to Available stock).");
        }
        redirect('pages/quick_donate.php');
    } catch (Throwable $e) {
        db_rollback();
        set_flash('danger', $e->getMessage());
        redirect('pages/quick_donate.php');
    }
}

$preselectDonorId = (int)($_GET['donor_id'] ?? 0);
$preselectBg = trim((string)($_GET['blood_group'] ?? ''));
if (!in_array($preselectBg, $bloodGroups, true)) {
    $preselectBg = '';
}
$activeDonors = db_fetch_all("SELECT id, donor_code, full_name, mobile, blood_group, city, donor_type FROM donors WHERE is_deleted = 0 AND status = 'Active' AND donor_type != 'External Purchase' ORDER BY id DESC LIMIT 200");
$recentPatients = db_fetch_all("SELECT id, patient_code, full_name, blood_group, contact_phone FROM patients WHERE is_deleted = 0 ORDER BY id DESC LIMIT 120");
$recentRegistryDonors = db_fetch_all("SELECT id, donor_code, full_name, mobile, blood_group, city, registration_date FROM donors WHERE is_deleted = 0 AND donor_type = 'Grouping Only' ORDER BY id DESC LIMIT 8");
$recentDonations = db_fetch_all(
    "SELECT bu.id AS unit_id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.inventory_status, bu.expiry_date, bu.collection_datetime,
            d.full_name AS donor_name, d.mobile, bc.short_code AS comp_code
     FROM blood_units bu
     INNER JOIN donors d ON d.id = bu.donor_id
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0 AND d.donor_type != 'External Purchase'
     ORDER BY bu.id DESC LIMIT 10"
);

$page_title = 'Donate Blood & Auto-Screen';
$page_subtitle = 'ڈونر اور بلڈ بیگ انٹری — Save donor, pick Simple or ELISA screening, and add directly to stock';
$breadcrumbs = [['label' => 'Donate Blood']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <div class="col-lg-8">
        <div class="bbms-card p-4">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('quick_donate')) ?>">

                <div class="mb-3">
                    <?php $qdInitMode = (($_GET['mode'] ?? '') === 'register') ? 'register' : ($preselectDonorId > 0 ? 'existing' : 'new'); ?>
                    <label class="form-label fw-bold small">1. Donor Details (ڈونر کی تفصیلات)</label>
                    <div class="btn-group w-100 mb-2" role="group">
                        <input type="radio" class="btn-check" name="donor_mode" id="modeNew" value="new" <?= $qdInitMode === 'new' ? 'checked' : '' ?>>
                        <label class="btn btn-sm btn-outline-danger" for="modeNew"><i class="bi bi-person-plus me-1"></i>New Donor + Bag</label>
                        <input type="radio" class="btn-check" name="donor_mode" id="modeExisting" value="existing" <?= $qdInitMode === 'existing' ? 'checked' : '' ?>>
                        <label class="btn btn-sm btn-outline-primary" for="modeExisting"><i class="bi bi-people me-1"></i>Existing Donor</label>
                        <input type="radio" class="btn-check" name="donor_mode" id="modeRegisterOnly" value="register_only" <?= $qdInitMode === 'register' ? 'checked' : '' ?>>
                        <label class="btn btn-sm btn-outline-dark" for="modeRegisterOnly"><i class="bi bi-person-check me-1"></i>Grouping Only (صرف ڈونر رجسٹر)</label>
                    </div>

                    <div id="newDonorFields" class="border rounded p-3 bg-light">
                        <div class="row g-2">
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold">Full Name *</label>
                                <input type="text" name="new_full_name" class="form-control" placeholder="Donor Full Name">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Phone / Mobile *</label>
                                <input type="text" name="new_mobile" class="form-control" placeholder="0300-1234567">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold">Blood Group *</label>
                                <select name="new_blood_group" class="form-select">
                                    <option value="">-- Select --</option>
                                    <?php foreach ($bloodGroups as $bg): ?><option value="<?= e($bg) ?>" <?= $preselectBg === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold">Gender</label>
                                <select name="new_gender" class="form-select">
                                    <option value="Male">Male</option>
                                    <option value="Female">Female</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-semibold">Age (Yrs)</label>
                                <input type="number" name="new_age" id="qdAge" class="form-control" value="26" min="18" max="65">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold">Date of Birth (DD/MM/YYYY)</label>
                                <input type="text" name="new_dob" id="qdDob" data-pk-date="1" class="form-control" value="<?= e(date('d/m/Y', strtotime('-26 years'))) ?>" placeholder="DD/MM/YYYY">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">City</label>
                                <input type="text" name="new_city" list="qdCityList" class="form-control" value="" placeholder="Enter City">
                                <datalist id="qdCityList">
                                    <option value="Gujranwala">
                                    <option value="Wazirabad">
                                    <option value="Sialkot">
                                    <option value="Lahore">
                                    <option value="Islamabad">
                                    <option value="Rawalpindi">
                                </datalist>
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-semibold">Address</label>
                                <input type="text" name="new_address" class="form-control" placeholder="House / Street / Area">
                            </div>
                        </div>
                        <div id="quickRegOnlyBar" class="mt-3 pt-2 border-top d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <span class="small text-muted"><i class="bi bi-info-circle text-primary me-1"></i>Only Blood Grouping / Call-Later? Save straight to <strong>Donors List</strong> without taking a bag:</span>
                            <button type="submit" name="submit_action" value="register_only" formnovalidate class="btn btn-sm btn-primary fw-semibold text-nowrap">
                                <i class="bi bi-person-check me-1"></i>Add to Donor List Only (صرف رجسٹر)
                            </button>
                        </div>
                    </div>

                    <div id="existingDonorFields" class="border rounded p-3 bg-light d-none">
                        <label class="form-label small fw-semibold">Search &amp; Select Existing Donor</label>
                        <input type="text" class="form-control form-control-sm mb-2" placeholder="Type name, mobile, or blood group..." data-filter-select="qdExistingSelect">
                        <select name="existing_donor_id" id="qdExistingSelect" class="form-select">
                            <option value="">-- Choose Donor --</option>
                            <?php foreach ($activeDonors as $ad): ?>
                            <option value="<?= (int)$ad['id'] ?>" <?= $preselectDonorId === (int)$ad['id'] ? 'selected' : '' ?>><?= e($ad['full_name']) ?> (<?= e(format_blood_group($ad['blood_group'])) ?>) &mdash; <?= e($ad['mobile']) ?> [<?= e($ad['city']) ?>]</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="mb-3" id="bagSectionWrap">
                    <label class="form-label fw-bold small">2. Blood Bag &amp; Collection Details</label>
                    <div class="row g-2 border rounded p-3 bg-light mx-0">
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Blood Bag Number *</label>
                            <input type="text" name="bag_number" class="form-control fw-bold" value="<?= e($previewBagNo) ?>" placeholder="Scan or enter Bag #">
                            <div class="form-text" style="font-size:0.7rem;">Auto-suggested or enter physical bag #</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Component / Type</label>
                            <select name="component_id" id="qdCompSelect" class="form-select">
                                <?php foreach ($components as $cp): ?>
                                <option value="<?= (int)$cp['id'] ?>" data-shelf="<?= (int)$cp['default_shelf_life_days'] ?>" <?= $cp['code'] === 'WB' ? 'selected' : '' ?>>
                                    <?= e($cp['name']) ?> (<?= e($cp['short_code']) ?>)
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Expiry Date (DD/MM/YYYY)</label>
                            <input type="text" name="expiry_date" id="qdExpiry" data-pk-date="1" class="form-control" value="<?= e(date('d/m/Y', strtotime('+35 days'))) ?>" placeholder="DD/MM/YYYY" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small">Bag Volume (mL)</label>
                            <input type="number" name="volume_ml" class="form-control" value="450" min="50" max="650">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small">Donor Weight (kg)</label>
                            <input type="number" step="0.5" name="weight_kg" class="form-control" value="65" min="40" max="180">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small">Hemoglobin (g/dL)</label>
                            <input type="number" step="0.1" name="hemoglobin_gdl" class="form-control" value="13.5" min="8" max="20">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">For Patient / Reference <span class="text-muted fw-normal">(Optional — اگر کسی مریض کے لیے ہو)</span></label>
                            <select name="patient_id" class="form-select form-select-sm">
                                <option value="0">-- General Stock (No Specific Patient) --</option>
                                <?php foreach ($recentPatients as $rp): ?>
                                <option value="<?= (int)$rp['id'] ?>"><?= e($rp['full_name']) ?> [<?= e($rp['patient_code']) ?>]<?= $rp['contact_phone'] ? ' — ' . e($rp['contact_phone']) : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Patient Reference Note <span class="text-muted fw-normal">(Optional)</span></label>
                            <input type="text" name="patient_ref_note" class="form-control form-control-sm" placeholder="e.g. Replacement for Patient / Slip #">
                        </div>
                    </div>
                </div>

                <div class="mb-3" id="screeningSectionWrap">
                    <label class="form-label fw-bold small">3. Select Screening Method (آٹومیٹڈ اسکریننگ طریقہ منتخب کریں)</label>
                    <div class="row g-2">
                        <div class="col-md-6">
                            <input type="radio" class="btn-check" name="screening_method" id="scrSimple" value="simple" checked>
                            <label class="btn btn-outline-primary w-100 text-start p-3 h-100" for="scrSimple">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <strong><i class="bi bi-lightning-charge me-1"></i>Simple Screening</strong>
                                    <span class="badge bg-primary-subtle text-primary">Rapid / ICT</span>
                                </div>
                                <div class="small text-muted">Applies saved Simple Screening steps automatically.</div>
                            </label>
                        </div>
                        <div class="col-md-6">
                            <input type="radio" class="btn-check" name="screening_method" id="scrElisa" value="elisa">
                            <label class="btn btn-outline-danger w-100 text-start p-3 h-100" for="scrElisa">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <strong><i class="bi bi-shield-check me-1"></i>ELISA Screening</strong>
                                    <span class="badge bg-danger-subtle text-danger">Full ELISA</span>
                                </div>
                                <div class="small text-muted">Applies saved ELISA Screening steps automatically.</div>
                            </label>
                        </div>
                    </div>

                    <div class="border rounded p-2 mt-2 bg-white small" id="scrStepsPreview">
                        <div class="fw-semibold text-muted mb-1"><i class="bi bi-check2-all text-success me-1"></i>Steps that will auto-run on Save:</div>
                        <div id="scrStepsList" class="d-flex flex-wrap gap-1"></div>
                    </div>

                    <div class="mt-2 d-flex align-items-center gap-3 small">
                        <span class="fw-semibold">Result Status:</span>
                        <div class="form-check form-check-inline mb-0">
                            <input class="form-check-input" type="radio" name="screening_outcome" id="outClear" value="Non-Reactive" checked>
                            <label class="form-check-label text-success fw-semibold" for="outClear">Non-Reactive / Clear (+1 Available Stock)</label>
                        </div>
                        <div class="form-check form-check-inline mb-0">
                            <input class="form-check-input" type="radio" name="screening_outcome" id="outReact" value="Reactive">
                            <label class="form-check-label text-danger" for="outReact">Reactive (Quarantine)</label>
                        </div>
                    </div>
                </div>

                <button type="submit" name="submit_action" value="donate" id="qdMainSubmitBtn" class="btn btn-blood btn-lg w-100">
                    <i class="bi bi-plus-circle me-2"></i><span id="qdMainSubmitLbl">Save Donor, Auto-Screen &amp; Add Bag to Stock</span>
                </button>
            </form>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="bbms-card p-3 mb-3">
            <div class="fw-bold small mb-2"><i class="bi bi-info-circle text-primary me-1"></i>Recent Donations &amp; Bags Added</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0" style="font-size:0.8rem;">
                    <thead><tr><th>Bag #</th><th>Donor / BG</th><th>Method</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php foreach ($recentDonations as $rd): $rdBag = bbms_display_bag_no($rd['barcode']); ?>
                        <tr>
                            <td class="fw-semibold"><?= $rdBag !== '' ? '<code>' . e($rdBag) . '</code>' : '<span class="text-muted">No Bag #</span>' ?><br><span class="text-muted" style="font-size:0.7rem;">Exp: <?= e(format_date($rd['expiry_date'])) ?></span></td>
                            <td><?= e($rd['donor_name']) ?><br><?= blood_group_badge($rd['confirmed_blood_group'] ?: $rd['initial_blood_group']) ?></td>
                            <td><span class="badge bg-light text-dark border"><?= e(bbms_unit_screening_method((int)$rd['unit_id'])) ?></span></td>
                            <td><?= status_badge($rd['inventory_status']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($recentDonations)): ?><tr><td colspan="4" class="text-muted text-center py-3">No donations yet.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="bbms-card p-3 mb-3">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="fw-bold small"><i class="bi bi-person-check text-primary me-1"></i>Grouping / Call-Later Donors</span>
                <a href="<?= e(url('pages/donors.php')) ?>" class="small text-decoration-none">All Donors</a>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0" style="font-size:0.78rem;">
                    <thead><tr><th>Donor</th><th>Group</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach ($recentRegistryDonors as $rg): ?>
                        <tr>
                            <td><strong><?= e($rg['full_name']) ?></strong><div class="text-muted"><?= e($rg['mobile']) ?></div></td>
                            <td><?= blood_group_badge($rg['blood_group']) ?></td>
                            <td><a href="<?= e(url('pages/quick_donate.php?donor_id=' . (int)$rg['id'])) ?>" class="btn btn-sm btn-outline-danger py-0 px-2">Donate</a></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($recentRegistryDonors)): ?><tr><td colspan="3" class="text-muted text-center py-2">No grouping-only donors yet.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="bbms-card p-3">
            <div class="fw-bold small mb-2">Quick Links</div>
            <div class="d-grid gap-2">
                <a href="<?= e(url('pages/stock_purchase.php')) ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-bag-plus me-1"></i>Bulk Stock Purchase (Buy Multiple Bags)</a>
                <a href="<?= e(url('pages/quick_issue.php')) ?>" class="btn btn-sm btn-outline-danger"><i class="bi bi-truck me-1"></i>Issue / Sell Blood to Patient</a>
                <a href="<?= e(url('pages/rates_settings.php')) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-sliders me-1"></i>Edit Screening Steps &amp; Rates</a>
            </div>
        </div>
    </div>
</div>

<?php
$methodsJson = json_encode(['simple' => $methods['simple']['steps'], 'elisa' => $methods['elisa']['steps']]);
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const mNew = document.getElementById("modeNew");
    const mEx = document.getElementById("modeExisting");
    const mReg = document.getElementById("modeRegisterOnly");
    const bNew = document.getElementById("newDonorFields");
    const bEx = document.getElementById("existingDonorFields");
    const regBar = document.getElementById("quickRegOnlyBar");
    const bagWrap = document.getElementById("bagSectionWrap");
    const scrWrap = document.getElementById("screeningSectionWrap");
    const expInput = document.getElementById("qdExpiry");
    const mainBtn = document.getElementById("qdMainSubmitBtn");
    const mainLbl = document.getElementById("qdMainSubmitLbl");
    function syncDonorMode() {
        const isEx = mEx.checked;
        const isReg = mReg.checked;
        bNew.classList.toggle("d-none", isEx);
        bEx.classList.toggle("d-none", !isEx);
        if (regBar) regBar.classList.toggle("d-none", isEx || isReg);
        if (bagWrap) bagWrap.classList.toggle("d-none", isReg);
        if (scrWrap) scrWrap.classList.toggle("d-none", isReg);
        if (expInput) expInput.required = !isReg;
        if (mainBtn && mainLbl) {
            mainBtn.value = isReg ? "register_only" : "donate";
            mainBtn.classList.toggle("btn-blood", !isReg);
            mainBtn.classList.toggle("btn-primary", isReg);
            mainLbl.textContent = isReg
                ? "Save Donor to Donor List Only (صرف ڈونر رجسٹر کریں)"
                : "Save Donor, Auto-Screen & Add Bag to Stock";
        }
    }
    mNew.addEventListener("change", syncDonorMode);
    mEx.addEventListener("change", syncDonorMode);
    mReg.addEventListener("change", syncDonorMode);
    syncDonorMode();

    function fmtPkDate(d) {
        return String(d.getDate()).padStart(2, "0") + "/" + String(d.getMonth() + 1).padStart(2, "0") + "/" + d.getFullYear();
    }
    function parsePkDate(val) {
        const m = String(val || "").trim().match(/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})$/);
        if (m) {
            let y = parseInt(m[3], 10);
            if (y < 100) y += 2000;
            const d = new Date(y, parseInt(m[2], 10) - 1, parseInt(m[1], 10));
            return isNaN(d.getTime()) ? null : d;
        }
        const iso = String(val || "").trim().match(/^(\d{4})-(\d{2})-(\d{2})$/);
        if (iso) {
            const d = new Date(parseInt(iso[1], 10), parseInt(iso[2], 10) - 1, parseInt(iso[3], 10));
            return isNaN(d.getTime()) ? null : d;
        }
        return null;
    }

    const ageEl = document.getElementById("qdAge");
    const dobEl = document.getElementById("qdDob");
    ageEl.addEventListener("input", function(){
        const a = parseInt(this.value || "0", 10);
        if (a >= 16 && a <= 80) {
            const d = new Date();
            d.setFullYear(d.getFullYear() - a);
            dobEl.value = fmtPkDate(d);
            dobEl.dispatchEvent(new Event("change", { bubbles: true }));
        }
    });
    dobEl.addEventListener("change", function(){
        const b = parsePkDate(this.value);
        if (!b) return;
        const now = new Date();
        let age = now.getFullYear() - b.getFullYear();
        const m = now.getMonth() - b.getMonth();
        if (m < 0 || (m === 0 && now.getDate() < b.getDate())) age--;
        if (age > 0) ageEl.value = age;
    });

    const compSel = document.getElementById("qdCompSelect");
    const expEl = document.getElementById("qdExpiry");
    compSel.addEventListener("change", function(){
        const opt = this.options[this.selectedIndex];
        const days = parseInt(opt.getAttribute("data-shelf") || "35", 10);
        const d = new Date();
        d.setDate(d.getDate() + days);
        expEl.value = fmtPkDate(d);
        expEl.dispatchEvent(new Event("change", { bubbles: true }));
    });

    const stepsMap = ' . $methodsJson . ';
    const listEl = document.getElementById("scrStepsList");
    function renderSteps() {
        const key = document.getElementById("scrElisa").checked ? "elisa" : "simple";
        listEl.innerHTML = "";
        (stepsMap[key] || []).forEach(function(st){
            const sp = document.createElement("span");
            sp.className = "badge bg-success-subtle text-success border border-success-subtle";
            sp.textContent = st;
            listEl.appendChild(sp);
        });
    }
    document.getElementById("scrSimple").addEventListener("change", renderSteps);
    document.getElementById("scrElisa").addEventListener("change", renderSteps);
    renderSteps();
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
