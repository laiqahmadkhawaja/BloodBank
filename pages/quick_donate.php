<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('donations.create');

$bloodGroups = get_blood_groups();
$wbComp = db_fetch_one("SELECT * FROM blood_components WHERE code = 'WB' AND is_deleted = 0 LIMIT 1");
$quarLoc = db_fetch_one("SELECT id FROM storage_locations WHERE storage_type LIKE '%Quarantine%' AND is_deleted = 0 LIMIT 1")
    ?: db_fetch_one("SELECT id FROM storage_locations WHERE is_deleted = 0 LIMIT 1");
$screeningTests = get_lookups('screening_test');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $subToken = $_POST['sub_token'] ?? '';
    if (!consume_submission_token('quick_donate', $subToken)) {
        set_flash('warning', 'Duplicate submission prevented.');
        redirect('pages/quick_donate.php');
    }

    $donorMode = $_POST['donor_mode'] ?? 'existing';
    $donorId = (int)($_POST['existing_donor_id'] ?? 0);
    $weight = max(30, (float)($_POST['weight_kg'] ?? 65));
    $hb = max(5, (float)($_POST['hemoglobin_gdl'] ?? 13.5));
    $bpSys = max(60, (int)($_POST['bp_systolic'] ?? 120));
    $bpDia = max(40, (int)($_POST['bp_diastolic'] ?? 80));
    $volume = max(250, (int)($_POST['volume_ml'] ?? 450));
    $donType = trim((string)($_POST['donation_type'] ?? 'Whole Blood'));

    db_begin();
    try {
        $uid = (int)current_user()['id'];

        if ($donorMode === 'new') {
            require_perm('donors.create');
            $fullName = trim((string)($_POST['new_full_name'] ?? ''));
            $mobile = trim((string)($_POST['new_mobile'] ?? ''));
            $bg = trim((string)($_POST['new_blood_group'] ?? ''));
            $city = trim((string)($_POST['new_city'] ?? 'Islamabad'));
            $gender = trim((string)($_POST['new_gender'] ?? 'Male'));
            $age = max(18, min(65, (int)($_POST['new_age'] ?? 25)));
            $dob = date('Y-m-d', strtotime("-{$age} years"));

            if ($fullName === '' || $mobile === '' || !in_array($bg, $bloodGroups, true)) {
                throw new RuntimeException('Please enter Donor Name, Mobile Number, and Blood Group.');
            }
            $dup = db_fetch_one("SELECT id, donor_code, full_name FROM donors WHERE is_deleted = 0 AND mobile = ?", [$mobile]);
            if ($dup) {
                throw new RuntimeException("This mobile number is already registered under {$dup['donor_code']} ({$dup['full_name']}). Please select them from Existing Donor.");
            }
            $donorCode = next_document_number('donor');
            $donorId = db_insert(
                "INSERT INTO donors (donor_code, full_name, gender, dob, mobile, address, city, blood_group, donor_type, registration_date, status, contact_permission, whatsapp_opt_in, consent_signed, consent_date, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Voluntary', CURDATE(), 'Active', 1, 1, 1, NOW(), ?)",
                [$donorCode, $fullName, $gender, $dob, $mobile, $city, $city, $bg, $uid]
            );
            audit_log('DONOR_CREATED', 'donors', $donorId, $donorCode);
        }

        $donor = db_fetch_one("SELECT * FROM donors WHERE id = ? AND is_deleted = 0", [$donorId], 'i');
        if (!$donor) {
            throw new RuntimeException('Please select or register a valid donor.');
        }
        if ($donor['status'] !== 'Active') {
            throw new RuntimeException("Donor {$donor['donor_code']} is currently {$donor['status']} and cannot donate.");
        }

        // Screening step (auto-approved only if user has donor_screening.approve permission)
        $canApproveScr = has_perm('donor_screening.approve');
        $eligStatus = $canApproveScr ? 'Eligible' : 'Pending Screening';
        $scrId = db_insert(
            "INSERT INTO donor_screenings (donor_id, screening_date, bp_systolic, bp_diastolic, temperature_c, pulse_bpm, weight_kg, hemoglobin_gdl, questionnaire_json, eligibility_status, medical_officer_id, medical_officer_remarks, approved_by, approved_at, created_by)
             VALUES (?, NOW(), ?, ?, 36.7, 74, ?, ?, '{\"feeling_well\":true}', ?, ?, 'Quick Donate health check', ?, ?, ?)",
            [$donorId, $bpSys, $bpDia, $weight, $hb, $eligStatus, ($canApproveScr ? $uid : null), ($canApproveScr ? $uid : null), ($canApproveScr ? date('Y-m-d H:i:s') : null), $uid]
        );

        $donCode = next_document_number('donation');
        if (!$canApproveScr) {
            $donId = db_insert(
                "INSERT INTO donations (donation_code, donor_id, screening_id, donation_date, donation_time, donation_type, collection_location, collection_staff_id, status, created_by)
                 VALUES (?, ?, ?, CURDATE(), CURTIME(), ?, 'Main Donor Hall', ?, 'Screening Pending', ?)",
                [$donCode, $donorId, $scrId, $donType, $uid, $uid]
            );
            audit_log('DONATION_REGISTERED', 'donations', $donId, $donCode);
            db_commit();
            set_flash('info', "Donor & Donation {$donCode} saved! Waiting for Medical Officer screening approval before bag collection.");
            redirect('pages/donations.php?view=' . $donId);
        }

        // Authorized user: complete collection and create Blood Bag immediately
        $donId = db_insert(
            "INSERT INTO donations (donation_code, donor_id, screening_id, donation_date, donation_time, donation_type, collection_location, collection_staff_id, medical_officer_id, status, reaction_recorded, created_by)
             VALUES (?, ?, ?, CURDATE(), CURTIME(), ?, 'Main Donor Hall', ?, ?, 'Collected', 1, ?)",
            [$donCode, $donorId, $scrId, $donType, $uid, $uid, $uid]
        );

        $bagCode = next_document_number('blood_bag');
        $shelfDays = (int)($wbComp['default_shelf_life_days'] ?? 35);
        $expDate = date('Y-m-d', strtotime("+{$shelfDays} days"));
        $locId = (int)($quarLoc['id'] ?? 1);
        $qr = json_encode(['unit' => $bagCode, 'don' => $donCode, 'bg' => $donor['blood_group'], 'exp' => $expDate]);

        $unitId = db_insert(
            "INSERT INTO blood_units (unit_code, barcode, qr_data, donation_id, donor_id, component_id, is_component, collection_datetime, collection_staff_id, bag_type, anticoagulant_type, volume_ml, initial_blood_group, group_status, testing_status, processing_status, inventory_status, storage_location_id, expiry_date, is_quarantined, quarantine_reason)
             VALUES (?, ?, ?, ?, ?, ?, 0, NOW(), ?, 'Triple Bag', 'CPDA-1', ?, ?, 'Pending', 'Pending', 'Unprocessed', 'Testing Pending', ?, ?, 1, 'Awaiting Mandatory Lab Screening')",
            [$bagCode, $bagCode, $qr, $donId, $donorId, (int)($wbComp['id'] ?? 1), $uid, $volume, $donor['blood_group'], $locId, $expDate]
        );

        db_insert(
            "INSERT INTO blood_group_tests (blood_unit_id, sample_id, abo_group, rh_factor, status, tested_at) VALUES (?, ?, ?, ?, 'Pending', NOW())",
            [$unitId, 'SMP-' . $bagCode, preg_replace('/[+-]/', '', $donor['blood_group']), (str_ends_with($donor['blood_group'], '-') ? 'Negative' : 'Positive')]
        );
        foreach ($screeningTests as $st) {
            db_insert(
                "INSERT INTO blood_unit_tests (blood_unit_id, test_code, test_name, sample_id, method_kit, result, is_mandatory) VALUES (?, ?, ?, ?, ?, 'Pending', ?)",
                [$unitId, $st['item_code'], $st['item_label'], 'SMP-' . $bagCode, ($st['meta']['default_method'] ?? 'ELISA'), (!empty($st['meta']['mandatory']) ? 1 : 0)]
            );
        }

        $rctCode = next_document_number('reaction');
        db_insert(
            "INSERT INTO donor_reactions (reaction_code, donation_id, donor_id, reaction_time, symptoms, severity, intervention, staff_id, outcome)
             VALUES (?, ?, ?, NOW(), 'None', 'No reaction', 'Standard rest & fluids', ?, 'Completed')",
            [$rctCode, $donId, $donorId, $uid]
        );

        record_inventory_movement([
            'blood_unit_id' => $unitId, 'from_status' => null, 'to_status' => 'Testing Pending',
            'from_location_id' => null, 'to_location_id' => $locId,
            'transaction_type' => 'Collection', 'reference_type' => 'donation', 'reference_id' => $donId, 'reference_code' => $donCode,
            'reason' => 'Quick Donate collection completed; routed to laboratory',
        ]);

        $intDays = $donor['gender'] === 'Female' ? (int)setting('donation_interval_female_days', 120) : (int)setting('donation_interval_male_days', 90);
        db_exec("UPDATE donors SET last_donation_date = CURDATE(), next_eligible_date = DATE_ADD(CURDATE(), INTERVAL ? DAY), total_donations = total_donations + 1 WHERE id = ?", [$intDays, $donorId], 'ii');

        audit_log('QUICK_DONATE_COMPLETED', 'donations', $donId, $donCode, null, ['donor' => $donor['donor_code'], 'bag' => $bagCode]);
        db_commit();
        set_flash('success', "Donation Complete! Blood Bag {$bagCode} created and sent for Lab Testing.");
        redirect('pages/donations.php?view=' . $donId);
    } catch (Throwable $e) {
        db_rollback();
        set_flash('danger', $e->getMessage());
        redirect('pages/quick_donate.php');
    }
}

$activeDonors = db_fetch_all("SELECT id, donor_code, full_name, mobile, blood_group, city FROM donors WHERE is_deleted = 0 AND status = 'Active' ORDER BY id DESC LIMIT 200");

$page_title = 'Donate Blood (Quick 1-Step)';
$page_subtitle = 'خون عطیہ کریں — Fast walk-in donor registration and blood bag collection';
$breadcrumbs = [['label' => 'Donate Blood']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="bbms-card p-4 mx-auto" style="max-width: 780px;">
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('quick_donate')) ?>">

        <div class="mb-3">
            <label class="form-label fw-bold small">Step 1: Who is donating?</label>
            <div class="btn-group w-100" role="group">
                <input type="radio" class="btn-check" name="donor_mode" id="modeNew" value="new" checked>
                <label class="btn btn-outline-danger" for="modeNew"><i class="bi bi-person-plus me-1"></i>New Donor (نیا ڈونر)</label>
                <input type="radio" class="btn-check" name="donor_mode" id="modeExisting" value="existing">
                <label class="btn btn-outline-primary" for="modeExisting"><i class="bi bi-people me-1"></i>Existing Donor (پہلے سے رجسٹرڈ)</label>
            </div>
        </div>

        <div id="newDonorFields" class="border rounded p-3 bg-light mb-3">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small fw-semibold">Full Name (نام) *</label>
                    <input type="text" name="new_full_name" class="form-control" placeholder="e.g. Ali Raza">
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-semibold">Mobile Number (موبائل نمبر) *</label>
                    <input type="text" name="new_mobile" class="form-control" placeholder="0300-1234567">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">Blood Group (بلڈ گروپ) *</label>
                    <select name="new_blood_group" class="form-select">
                        <option value="">-- Select --</option>
                        <?php foreach ($bloodGroups as $bg): ?><option value="<?= e($bg) ?>"><?= e($bg) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">City (شہر) *</label>
                    <input type="text" name="new_city" class="form-control" value="Islamabad">
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold">Age (عمر)</label>
                    <input type="number" name="new_age" class="form-control" value="26" min="18" max="65">
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold">Gender</label>
                    <select name="new_gender" class="form-select"><option value="Male">Male</option><option value="Female">Female</option></select>
                </div>
            </div>
        </div>

        <div id="existingDonorFields" class="border rounded p-3 bg-light mb-3 d-none">
            <label class="form-label small fw-semibold">Search &amp; Pick Donor</label>
            <input type="text" class="form-control form-control-sm mb-2" placeholder="Type name, mobile, or blood group..." data-filter-select="qdExistingSelect">
            <select name="existing_donor_id" id="qdExistingSelect" class="form-select">
                <option value="">-- Choose Donor --</option>
                <?php foreach ($activeDonors as $ad): ?>
                <option value="<?= (int)$ad['id'] ?>"><?= e($ad['full_name']) ?> (<?= e($ad['blood_group']) ?>) &mdash; <?= e($ad['mobile']) ?> [<?= e($ad['city']) ?>]</option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="mb-3">
            <label class="form-label fw-bold small">Step 2: Basic Health Check &amp; Collection</label>
            <div class="row g-2">
                <div class="col-6 col-md-3">
                    <label class="form-label small">Weight (kg)</label>
                    <input type="number" step="0.5" name="weight_kg" class="form-control" value="65" min="45" max="180" required>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label small">Hemoglobin (Hb)</label>
                    <input type="number" step="0.1" name="hemoglobin_gdl" class="form-control" value="13.5" min="8" max="20" required>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label small">Bag Volume (mL)</label>
                    <input type="number" name="volume_ml" class="form-control" value="450" min="250" max="600" required>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label small">Type</label>
                    <select name="donation_type" class="form-select">
                        <option value="Whole Blood">Whole Blood</option>
                        <option value="Platelet Donation">Platelets</option>
                        <option value="Plasma Donation">Plasma</option>
                    </select>
                </div>
            </div>
        </div>

        <div class="form-check mb-3 small">
            <input class="form-check-input" type="checkbox" id="qdConsent" required checked>
            <label class="form-check-label" for="qdConsent">Donor feels healthy today and consents to voluntary blood donation.</label>
        </div>

        <button type="submit" class="btn btn-blood btn-lg w-100">
            <i class="bi bi-heart-pulse me-2"></i>Save Donation &amp; Generate Bag ID
        </button>
    </form>
</div>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const mNew = document.getElementById("modeNew");
    const mEx = document.getElementById("modeExisting");
    const bNew = document.getElementById("newDonorFields");
    const bEx = document.getElementById("existingDonorFields");
    function sync() {
        if (mEx.checked) {
            bNew.classList.add("d-none");
            bEx.classList.remove("d-none");
        } else {
            bEx.classList.add("d-none");
            bNew.classList.remove("d-none");
        }
    }
    mNew.addEventListener("change", sync);
    mEx.addEventListener("change", sync);
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
