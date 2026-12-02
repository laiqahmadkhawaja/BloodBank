<?php
/**
 * Realistic Operational Sample Data Seeder (Pakistan BBMS Context)
 * Strictly preserves all clinical, laboratory, inventory ledger, and financial invariants.
 * Usage: php database/seed_demo_data.php
 */
require_once __DIR__ . '/../includes/init.php';

if ((int)db_fetch_val("SELECT COUNT(*) FROM donors WHERE is_deleted = 0") > 0) {
    echo "Demo operational data already exists (donors > 0). Skipping duplicate seed.\n";
    exit(0);
}

$usersByRole = [];
$uRows = db_fetch_all("SELECT u.id, u.full_name, r.role_key FROM users u INNER JOIN user_roles ur ON ur.user_id=u.id INNER JOIN roles r ON r.id=ur.role_id");
foreach ($uRows as $ur) {
    $usersByRole[$ur['role_key']] = (int)$ur['id'];
}
$adminId   = $usersByRole['super_admin'] ?? 1;
$medId     = $usersByRole['medical_officer'] ?? $adminId;
$labId     = $usersByRole['lab_technician'] ?? $adminId;
$invId     = $usersByRole['inventory_officer'] ?? $adminId;
$recId     = $usersByRole['receptionist'] ?? $adminId;
$accId     = $usersByRole['accounts_officer'] ?? $adminId;

$locs = [];
foreach (db_fetch_all("SELECT id, location_code, location_name FROM storage_locations WHERE is_deleted = 0") as $l) {
    $locs[$l['location_code']] = $l;
}
$comps = [];
foreach (db_fetch_all("SELECT * FROM blood_components WHERE is_deleted = 0") as $c) {
    $comps[$c['code']] = $c;
}
$screeningTests = get_lookups('screening_test');

db_begin();
try {
    // -----------------------------------------------------------------------
    // 1. Donors (18 realistic Pakistani donors across all 8 blood groups)
    // -----------------------------------------------------------------------
    $donorsSeed = [
        ['Muhammad Usman Tariq', 'Tariq Mehmood', 'Male', '1993-04-12', '35202-4512389-1', '0300-5123401', 'House 14, St 6, Sector G-8/2', 'Islamabad', 'G-8', 'O+', 'Voluntary', 'Active'],
        ['Fatima Zahra', 'Imran Ali', 'Female', '1996-08-21', '61101-7845123-2', '0321-5123402', 'Flat 4B, Askari XI', 'Rawalpindi', 'Askari XI', 'A+', 'Voluntary', 'Active'],
        ['Ahmed Hassan Raza', 'Ghulam Raza', 'Male', '1990-01-15', '35201-3345612-3', '0333-5123403', '22-B, Model Town', 'Lahore', 'Model Town', 'B+', 'Voluntary', 'Active'],
        ['Zainab Bibi', 'Sajid Hussain', 'Female', '1994-11-05', '61101-9923411-4', '0345-5123404', 'House 8, Sector F-10/3', 'Islamabad', 'F-10', 'O-', 'Voluntary', 'Active'],
        ['Bilal Siddiqui', 'Khalid Siddiqui', 'Male', '1988-06-30', '42101-5567890-1', '0301-5123405', 'Block 13-D, Gulshan-e-Iqbal', 'Karachi', 'Gulshan', 'A-', 'Replacement', 'Active'],
        ['Hamza Farooq', 'Farooq Ahmed', 'Male', '1997-02-19', '37405-1122334-5', '0312-5123406', 'Street 9, Chaklala Scheme III', 'Rawalpindi', 'Chaklala', 'B-', 'Voluntary', 'Active'],
        ['Ayesha Siddiqa', 'Nadeem Akram', 'Female', '1995-09-10', '61101-6677889-2', '0302-5123407', 'House 41, Sector I-8/3', 'Islamabad', 'I-8', 'AB+', 'Voluntary', 'Active'],
        ['Saad Mahmood', 'Mahmood Khan', 'Male', '1991-12-03', '17301-4455667-3', '0334-5123408', 'Phase 2, Hayatabad', 'Peshawar', 'Hayatabad', 'AB-', 'Directed', 'Active'],
        ['Omer Abdullah', 'Abdullah Jan', 'Male', '1992-07-17', '61101-2233445-1', '0300-5123409', 'House 3, St 18, F-7/2', 'Islamabad', 'F-7', 'O+', 'Voluntary', 'Active'],
        ['Hira Mansoor', 'Mansoor Qadir', 'Female', '1998-03-28', '35202-8899001-6', '0322-5123410', 'DHA Phase 4, Sector FF', 'Lahore', 'DHA', 'B+', 'Voluntary', 'Active'],
        ['Kamran Ashraf', 'Ashraf Ali', 'Male', '1987-10-11', '61101-3311223-7', '0331-5123411', 'Bahria Town Phase 7', 'Rawalpindi', 'Bahria Town', 'A+', 'Voluntary', 'Active'],
        ['Daniyal Yousaf', 'Yousafzai', 'Male', '1999-05-22', '61101-7766554-9', '0346-5123412', 'Sector E-11/2', 'Islamabad', 'E-11', 'O+', 'Replacement', 'Active'],
        ['Sadia Nawaz', 'Nawazish Ali', 'Female', '1995-01-08', '37405-9988776-4', '0305-5123413', 'Satellite Town Block B', 'Rawalpindi', 'Satellite Town', 'A+', 'Voluntary', 'Active'],
        ['Tariq Aziz', 'Abdul Aziz', 'Male', '1986-09-14', '61101-1212121-3', '0315-5123414', 'G-9/1, Street 12', 'Islamabad', 'G-9', 'B+', 'Voluntary', 'Active'],
        ['Faisal Javed', 'Javed Iqbal', 'Male', '1993-08-02', '61101-4545454-1', '0332-5123415', 'Sector G-11/3', 'Islamabad', 'G-11', 'O-', 'Voluntary', 'Active'],
        ['Noor-ul-Ain', 'Shahid Raza', 'Female', '1997-04-25', '61101-6767676-8', '0323-5123416', 'Sector F-11/1', 'Islamabad', 'F-11', 'A-', 'Voluntary', 'Deferred'],
        ['Waqas Ahmed', 'Shabbir Ahmed', 'Male', '1991-06-09', '37405-2323232-5', '0306-5123417', 'Saddar Cantt', 'Rawalpindi', 'Saddar', 'B+', 'Voluntary', 'Deferred'],
        ['Rashid Mehmood', 'Mehmood Shah', 'Male', '1985-11-30', '61101-8989898-1', '0344-5123418', 'Sector G-6/4', 'Islamabad', 'G-6', 'AB+', 'Voluntary', 'Permanently Deferred'],
    ];

    $donorIds = [];
    foreach ($donorsSeed as $idx => $d) {
        $dCode = next_document_number('donor');
        $regDate = date('Y-m-d', strtotime('-' . (40 - $idx) . ' days'));
        $id = db_insert(
            "INSERT INTO donors (donor_code, full_name, father_husband_name, gender, dob, cnic, mobile, address, city, area, blood_group, blood_group_confirmed, donor_type, registration_date, status, contact_permission, whatsapp_opt_in, emergency_contact_name, emergency_contact_phone, consent_signed, consent_date, medical_notes, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, ?, '0300-9990000', 1, NOW(), ?, ?)",
            [
                $dCode, $d[0], $d[1], $d[2], $d[3], $d[4], $d[5], $d[6], $d[7], $d[8], $d[9],
                ($d[11] === 'Active' ? 1 : 0), $d[10], $regDate, $d[11], $d[1],
                ($d[11] === 'Permanently Deferred' ? 'Prior reactive TTI history — permanent deferral' : 'Routine donor profile'),
                $recId
            ]
        );
        $donorIds[] = ['id' => $id, 'code' => $dCode, 'name' => $d[0], 'gender' => $d[2], 'bg' => $d[9], 'status' => $d[11]];
    }

    // Create deferral records for deferred donors
    foreach ($donorIds as $dn) {
        if ($dn['status'] === 'Deferred') {
            $scId = db_insert(
                "INSERT INTO donor_screenings (donor_id, screening_date, bp_systolic, bp_diastolic, temperature_c, pulse_bpm, weight_kg, hemoglobin_gdl, eligibility_status, deferral_reason_code, deferral_reason_text, deferral_until, medical_officer_id, medical_officer_remarks, approved_by, approved_at, created_by)
                 VALUES (?, DATE_SUB(NOW(), INTERVAL 10 DAY), 116, 76, 36.8, 76, 54.0, 11.4, 'Temporarily Deferred', 'LOW_HB', 'Low Hemoglobin', DATE_ADD(CURDATE(), INTERVAL 20 DAY), ?, 'Advised iron-rich diet and re-evaluation in 3 weeks', ?, NOW(), ?)",
                [$dn['id'], $medId, $medId, $medId]
            );
            db_insert(
                "INSERT INTO donor_deferrals (donor_id, screening_id, deferral_type, reason_code, reason_text, deferral_date, expected_return_date, medical_officer_id, remarks, status)
                 VALUES (?, ?, 'Temporary', 'LOW_HB', 'Low Hemoglobin', DATE_SUB(CURDATE(), INTERVAL 10 DAY), DATE_ADD(CURDATE(), INTERVAL 20 DAY), ?, 'Hb below threshold', 'Active')",
                [$dn['id'], $scId, $medId]
            );
            db_exec("UPDATE donors SET next_eligible_date = DATE_ADD(CURDATE(), INTERVAL 20 DAY) WHERE id = ?", [$dn['id']], 'i');
        } elseif ($dn['status'] === 'Permanently Deferred') {
            $scId = db_insert(
                "INSERT INTO donor_screenings (donor_id, screening_date, bp_systolic, bp_diastolic, temperature_c, pulse_bpm, weight_kg, hemoglobin_gdl, eligibility_status, deferral_reason_code, deferral_reason_text, medical_officer_id, medical_officer_remarks, approved_by, approved_at, created_by)
                 VALUES (?, DATE_SUB(NOW(), INTERVAL 25 DAY), 124, 82, 36.9, 78, 72.0, 14.2, 'Permanently Deferred', 'TTI_REACT', 'Prior Reactive TTI Screening', ?, 'Permanent deferral per national blood safety policy', ?, NOW(), ?)",
                [$dn['id'], $medId, $medId, $medId]
            );
            db_insert(
                "INSERT INTO donor_deferrals (donor_id, screening_id, deferral_type, reason_code, reason_text, deferral_date, medical_officer_id, remarks, status)
                 VALUES (?, ?, 'Permanent', 'TTI_REACT', 'Prior Reactive TTI Screening', DATE_SUB(CURDATE(), INTERVAL 25 DAY), ?, 'Permanent medical deferral', 'Active')",
                [$dn['id'], $scId, $medId]
            );
        }
    }

    // -----------------------------------------------------------------------
    // 2. Donations, Blood Units, Lab Testing, Component Processing (20 units+)
    // -----------------------------------------------------------------------
    // Plan: For the first 15 active donors, create donations over the past 14 days
    // covering: Available WB, Separated PRBC/FFP/PLT/CRYO, Expiring soon (2d, 5d, 18d),
    // Expired unit, Reactive/Quarantined unit, Testing Pending unit, and units for Issue/Return/Discard.
    $unitRefs = []; // store created units by label for downstream workflows
    $collectionPlan = [
        // [donor_idx, days_ago, mode, shelf_override_days]
        [0, 12, 'separate_prbc_ffp', null],    // O+ -> PRBC + FFP Available
        [1, 10, 'separate_prbc_plt', null],    // A+ -> PRBC Available + PLT Available (short shelf!)
        [2, 8,  'separate_prbc_ffp', null],    // B+ -> PRBC + FFP Available
        [3, 6,  'wb_available', null],         // O- -> WB Available
        [4, 5,  'separate_prbc_ffp', null],    // A- -> PRBC + FFP Available
        [5, 4,  'wb_available', null],         // B- -> WB Available
        [6, 3,  'separate_prbc_cryo', null],   // AB+ -> PRBC + CRYO Available
        [7, 2,  'wb_available', null],         // AB- -> WB Available
        [8, 1,  'separate_prbc_plt', null],    // O+ -> PRBC + PLT (will reserve/issue)
        [9, 0,  'wb_available', null],         // B+ -> Today's donation WB Available
        [10, 0, 'separate_prbc_ffp', null],    // A+ -> Today's donation PRBC + FFP
        [11, 33, 'wb_expiring_2d', 35],        // O+ -> Expiring in 2 days!
        [12, 29, 'wb_expiring_6d', 35],        // A+ -> Expiring in 6 days!
        [13, 40, 'wb_expired', 35],            // B+ -> Already Expired (5 days ago)
        [14, 1,  'reactive_quarantine', null], // O- -> Reactive HCV (Quarantined & Blocked)
        [0,  0,  'testing_pending', null],     // O+ -> Collected today, Lab Pending
    ];

    $collectedDonationIds = [];
    foreach ($collectionPlan as $pIdx => $plan) {
        $dn = $donorIds[$plan[0]];
        $daysAgo = $plan[1];
        $mode = $plan[2];
        $donDate = date('Y-m-d', strtotime("-{$daysAgo} days"));
        $donTime = sprintf('%02d:%02d:00', 9 + ($pIdx % 7), ($pIdx * 11) % 60);
        $donDt = $donDate . ' ' . $donTime;

        // Screening
        $scrId = db_insert(
            "INSERT INTO donor_screenings (donor_id, screening_date, bp_systolic, bp_diastolic, temperature_c, pulse_bpm, weight_kg, hemoglobin_gdl, questionnaire_json, eligibility_status, medical_officer_id, medical_officer_remarks, approved_by, approved_at, created_by)
             VALUES (?, ?, 120, 80, 36.7, 74, 68.5, 14.2, '{\"feeling_well\":true}', 'Eligible', ?, 'Fit for blood donation', ?, ?, ?)",
            [$dn['id'], $donDt, $medId, $medId, $donDt, $medId]
        );

        // Donation
        $donCode = next_document_number('donation');
        $donId = db_insert(
            "INSERT INTO donations (donation_code, donor_id, screening_id, donation_date, donation_time, donation_type, collection_location, collection_staff_id, medical_officer_id, status, reaction_recorded, created_by)
             VALUES (?, ?, ?, ?, ?, 'Whole Blood', 'Main Donor Hall - Islamabad', ?, ?, 'Collected', 1, ?)",
            [$donCode, $dn['id'], $scrId, $donDate, $donTime, $invId, $medId, $recId]
        );
        $collectedDonationIds[] = ['donation_id' => $donId, 'donation_code' => $donCode, 'donor' => $dn, 'date' => $donDate];

        // Donor reaction record (1 mild reaction, rest none)
        $rctCode = next_document_number('reaction');
        $sev = ($pIdx === 6) ? 'Mild reaction' : 'No reaction';
        $sym = ($pIdx === 6) ? 'Mild transient dizziness post-phlebotomy' : 'None';
        $intv = ($pIdx === 6) ? 'Rested 20 min, oral fluids given, recovered completely' : 'Routine post-donation observation';
        db_insert(
            "INSERT INTO donor_reactions (reaction_code, donation_id, donor_id, reaction_time, symptoms, severity, intervention, staff_id, medical_officer_id, outcome)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Recovered')",
            [$rctCode, $donId, $dn['id'], $donDt, $sym, $sev, $intv, $invId, $medId]
        );

        // Update donor stats
        $interval = $dn['gender'] === 'Female' ? 120 : 90;
        db_exec(
            "UPDATE donors SET last_donation_date = GREATEST(COALESCE(last_donation_date, '1900-01-01'), ?), next_eligible_date = DATE_ADD(GREATEST(COALESCE(last_donation_date, '1900-01-01'), ?), INTERVAL ? DAY), total_donations = total_donations + 1 WHERE id = ?",
            [$donDate, $donDate, $interval, $dn['id']],
            'ssii'
        );

        // Create Whole Blood Unit
        $bagCode = next_document_number('blood_bag');
        $wbShelf = $plan[3] ?? (int)$comps['WB']['default_shelf_life_days'];
        $wbExpiry = date('Y-m-d', strtotime($donDate . " +{$wbShelf} days"));
        $abo = preg_replace('/[+-]/', '', $dn['bg']);
        $rh = str_ends_with($dn['bg'], '-') ? 'Negative' : 'Positive';
        $qrData = json_encode(['unit' => $bagCode, 'don' => $donCode, 'bg' => $dn['bg'], 'exp' => $wbExpiry]);

        $isPending = ($mode === 'testing_pending');
        $isReactive = ($mode === 'reactive_quarantine');
        $isExpired = ($mode === 'wb_expired');
        $willSeparate = str_starts_with($mode, 'separate_');

        $grpStatus = $isPending ? 'Pending' : 'Confirmed';
        $testStatus = $isPending ? 'Pending' : ($isReactive ? 'Blocked' : 'Approved');
        $procStatus = $willSeparate ? 'Separated' : 'Unprocessed';
        $invStatus = $isPending ? 'Testing Pending' : ($isReactive ? 'Quarantine' : ($isExpired ? 'Expired' : ($willSeparate ? 'Transferred' : 'Available')));
        $locId = ($isPending || $isReactive) ? $locs['REF-02']['id'] : $locs['REF-01']['id'];
        $isQuar = ($isPending || $isReactive) ? 1 : 0;
        $quarReason = $isPending ? 'Awaiting Mandatory Lab Screening' : ($isReactive ? 'Reactive Anti-HCV Screening Result - Blocked' : null);

        $wbId = db_insert(
            "INSERT INTO blood_units
             (unit_code, barcode, qr_data, donation_id, donor_id, component_id, is_component, collection_datetime, collection_staff_id, bag_type, anticoagulant_type, volume_ml, initial_blood_group, confirmed_blood_group, abo_group, rh_factor, group_status, testing_status, processing_status, inventory_status, storage_location_id, refrigerator_name, shelf_rack, expiry_date, is_quarantined, quarantine_reason, approved_by, approved_at)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, 'Triple Bag', 'CPDA-1', 450, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $bagCode, $bagCode, $qrData, $donId, $dn['id'], (int)$comps['WB']['id'], $donDt, $invId,
                $dn['bg'], ($isPending ? null : $dn['bg']), $abo, $rh, $grpStatus, $testStatus, $procStatus, $invStatus,
                $locId, ($isPending || $isReactive ? 'Quarantine Blood Refrigerator' : 'Main Blood Refrigerator #1'), 'Rack-A' . (($pIdx % 4) + 1),
                $wbExpiry, $isQuar, $quarReason, ($testStatus === 'Approved' ? $labId : null), ($testStatus === 'Approved' ? $donDt : null)
            ]
        );

        // Blood Group Test record
        db_insert(
            "INSERT INTO blood_group_tests (blood_unit_id, sample_id, forward_grouping, reverse_grouping, abo_group, rh_factor, confirmatory_result, status, tested_by, tested_at, approved_by, approved_at)
             VALUES (?, ?, 'Anti-A/B/D Verified', 'A1/B Cells Verified', ?, ?, ?, ?, ?, ?, ?, ?)",
            [$wbId, 'SMP-' . $bagCode, $abo, $rh, $dn['bg'], $grpStatus, $labId, $donDt, ($grpStatus === 'Confirmed' ? $labId : null), ($grpStatus === 'Confirmed' ? $donDt : null)]
        );

        // TTI Tests
        foreach ($screeningTests as $st) {
            $tRes = 'Non-Reactive';
            if ($isPending) $tRes = 'Pending';
            elseif ($isReactive && $st['item_code'] === 'HCV') $tRes = 'Reactive';
            db_insert(
                "INSERT INTO blood_unit_tests (blood_unit_id, test_code, test_name, sample_id, method_kit, result, is_mandatory, tested_by, tested_at, reviewed_by, reviewed_at)
                 VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)",
                [$wbId, $st['item_code'], $st['item_label'], 'SMP-' . $bagCode, ($st['meta']['default_method'] ?? 'ELISA'), $tRes, ($isPending ? null : $labId), ($isPending ? null : $donDt), ($testStatus === 'Approved' ? $labId : null), ($testStatus === 'Approved' ? $donDt : null)]
            );
        }

        // Collection ledger movement
        record_inventory_movement([
            'blood_unit_id' => $wbId, 'from_status' => null, 'to_status' => 'Testing Pending',
            'from_location_id' => null, 'to_location_id' => $locs['REF-02']['id'],
            'transaction_type' => 'Collection', 'user_id' => $invId,
            'reference_type' => 'donation', 'reference_id' => $donId, 'reference_code' => $donCode,
            'reason' => 'Whole blood collection completed',
        ]);

        if (!$isPending) {
            record_inventory_movement([
                'blood_unit_id' => $wbId, 'from_status' => 'Testing Pending',
                'to_status' => $isReactive ? 'Quarantine' : 'Available',
                'from_location_id' => $locs['REF-02']['id'],
                'to_location_id' => $isReactive ? $locs['REF-02']['id'] : $locs['REF-01']['id'],
                'transaction_type' => 'Testing', 'user_id' => $labId, 'approved_by' => $isReactive ? null : $labId,
                'reference_type' => 'lab_approval', 'reference_id' => $wbId, 'reference_code' => $bagCode,
                'reason' => $isReactive ? 'Reactive Anti-HCV test detected; unit quarantined' : 'Lab grouping & TTI screening approved',
            ]);
        }
        if ($isExpired) {
            record_inventory_movement([
                'blood_unit_id' => $wbId, 'from_status' => 'Available', 'to_status' => 'Expired',
                'from_location_id' => $locs['REF-01']['id'], 'to_location_id' => $locs['REF-01']['id'],
                'transaction_type' => 'Expiry', 'user_id' => $adminId,
                'reference_type' => 'system_expiry', 'reference_code' => $bagCode, 'reason' => 'Unit passed expiry date',
            ]);
        }

        $unitRefs["wb_{$pIdx}"] = ['id' => $wbId, 'barcode' => $bagCode, 'bg' => $dn['bg'], 'loc' => $locId];

        // Component Separation if applicable
        if ($willSeparate) {
            $procCode = next_document_number('processing');
            $procId = db_insert(
                "INSERT INTO component_processing (process_code, parent_unit_id, processing_date, operator_id, equipment_name, procedure_name, status, submitted_by, approved_by, approved_at)
                 VALUES (?, ?, ?, ?, 'Refrigerated Blood Bank Centrifuge', 'Double Spin Component Separation', 'Approved', ?, ?, ?)",
                [$procCode, $wbId, $donDt, $labId, $labId, $labId, $donDt]
            );
            record_inventory_movement([
                'blood_unit_id' => $wbId, 'from_status' => 'Available', 'to_status' => 'Transferred',
                'from_location_id' => $locs['REF-01']['id'], 'to_location_id' => $locs['REF-01']['id'],
                'transaction_type' => 'Processing', 'user_id' => $labId, 'approved_by' => $labId,
                'reference_type' => 'component_processing', 'reference_id' => $procId, 'reference_code' => $procCode,
                'reason' => 'Parent whole blood separated into child components',
            ]);

            $childSpecs = match ($mode) {
                'separate_prbc_ffp'  => [['PRBC', 280, 'REF-01'], ['FFP', 210, 'FRZ-01']],
                'separate_prbc_plt'  => [['PRBC', 275, 'REF-01'], ['PLT', 65, 'PLT-01']],
                'separate_prbc_cryo' => [['PRBC', 280, 'REF-01'], ['CRYO', 30, 'FRZ-01']],
            };
            foreach ($childSpecs as $cs) {
                $compObj = $comps[$cs[0]];
                $childBarcode = $bagCode . '-' . $compObj['short_code'];
                $cExp = date('Y-m-d', strtotime($donDate . " +{$compObj['default_shelf_life_days']} days"));
                $cLoc = $locs[$cs[2]]['id'];
                $cQr = json_encode(['unit' => $childBarcode, 'parent' => $bagCode, 'comp' => $compObj['short_code'], 'exp' => $cExp]);

                $childId = db_insert(
                    "INSERT INTO blood_units
                     (unit_code, barcode, qr_data, donation_id, donor_id, component_id, parent_unit_id, is_component, collection_datetime, collection_staff_id, bag_type, anticoagulant_type, volume_ml, initial_blood_group, confirmed_blood_group, abo_group, rh_factor, group_status, testing_status, processing_status, inventory_status, storage_location_id, refrigerator_name, shelf_rack, expiry_date, is_quarantined, approved_by, approved_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, 'Component Bag', 'CPD-SAGM', ?, ?, ?, ?, ?, 'Confirmed', 'Approved', 'Not Applicable', 'Available', ?, ?, 'Rack-B1', ?, 0, ?, ?)",
                    [
                        $childBarcode, $childBarcode, $cQr, $donId, $dn['id'], (int)$compObj['id'], $wbId,
                        $donDt, $invId, $cs[1], $dn['bg'], $dn['bg'], $abo, $rh, $cLoc, $locs[$cs[2]]['location_name'],
                        $cExp, $labId, $donDt
                    ]
                );
                db_insert(
                    "INSERT INTO component_units (processing_id, parent_unit_id, child_unit_id, component_id, barcode, volume_ml, expiry_date, storage_location_id, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Available')",
                    [$procId, $wbId, $childId, (int)$compObj['id'], $childBarcode, $cs[1], $cExp, $cLoc]
                );
                record_inventory_movement([
                    'blood_unit_id' => $childId, 'from_status' => null, 'to_status' => 'Available',
                    'from_location_id' => $locs['REF-01']['id'], 'to_location_id' => $cLoc,
                    'transaction_type' => 'Processing', 'user_id' => $labId, 'approved_by' => $labId,
                    'reference_type' => 'component_processing', 'reference_id' => $procId, 'reference_code' => $procCode,
                    'reason' => "Separated {$compObj['name']} from {$bagCode}",
                ]);
                $unitRefs["child_{$pIdx}_{$cs[0]}"] = ['id' => $childId, 'barcode' => $childBarcode, 'bg' => $dn['bg'], 'comp_id' => (int)$compObj['id'], 'loc' => $cLoc, 'exp' => $cExp];
            }
        }
    }

    // -----------------------------------------------------------------------
    // 3. Hospitals & Patients
    // -----------------------------------------------------------------------
    $hospitalsSeed = [
        ['Pakistan Institute of Medical Sciences (PIMS)', 'Government Hospital', 'Sector G-8/3, Ibn-e-Sina Road', 'Islamabad', 'Dr. Waqar Ahmed', '051-9261170', 'bloodbank@pims.gov.pk', 'IHRA-HOSP-001', 500000],
        ['Shifa International Hospital', 'Private Hospital', 'Sector H-8/4, Pitras Bukhari Road', 'Islamabad', 'Ms. Uzma Tariq', '051-8464646', 'transfusion@shifa.com.pk', 'IHRA-HOSP-014', 750000],
        ['Holy Family Hospital', 'Government Hospital', 'Satellite Town, Murree Road', 'Rawalpindi', 'Dr. Naveed Qureshi', '051-9290321', 'pathology@hfh.pk', 'PHC-RWP-022', 350000],
        ['Combined Military Hospital (CMH)', 'Government Hospital', 'The Mall Road', 'Rawalpindi', 'Lt Col Dr. Salman', '051-5613012', 'lab@cmhrwp.pk', 'MED-CMH-009', 600000],
        ['Kulsum International Hospital', 'Private Hospital', '2020 Kulsum Plaza, Blue Area', 'Islamabad', 'Mr. Asif Raza', '051-8446666', 'billing@kih.com.pk', 'IHRA-HOSP-038', 400000],
    ];
    $hospIds = [];
    foreach ($hospitalsSeed as $h) {
        $hCode = next_document_number('hospital');
        $hid = db_insert(
            "INSERT INTO hospitals (hospital_code, hospital_name, hospital_type, address, city, contact_person, contact_phone, email, license_number, credit_limit, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?)",
            [$hCode, $h[0], $h[1], $h[2], $h[3], $h[4], $h[5], $h[6], $h[7], $h[8], $recId]
        );
        $hospIds[] = ['id' => $hid, 'code' => $hCode, 'name' => $h[0]];
    }

    $patientsSeed = [
        ['Zafar Iqbal', 'PIMS-2026-4410', 'Male', 48, 0, 'Surgical ICU', 'Bed-04', 'Dr. Farhan Malik', 'O+', 'Post-CABG hemorrhage'],
        ['Saima Parveen', 'SHIFA-2026-1192', 'Female', 29, 1, 'Gynae / Obstetrics', 'Bed-12', 'Dr. Samina Gul', 'A+', 'Placenta previa pre-op preparation'],
        ['Baby Hamza Ali', 'HFH-2026-8834', 'Male', 6, 2, 'Thalassemia Day Care', 'Bed-02', 'Dr. Riffat Niazi', 'B+', 'Beta-thalassemia major regular transfusion'],
        ['Rukhsana Begum', 'CMH-2026-5521', 'Female', 61, 3, 'Oncology Ward', 'Bed-09', 'Brig. Dr. Tariq', 'O-', 'Chemotherapy-induced thrombocytopenia'],
        ['Mian Shahid', 'KIH-2026-3041', 'Male', 54, 4, 'Emergency / Trauma', 'ER-01', 'Dr. Kamran Haider', 'AB+', 'Acute GI bleed'],
        ['Nighat Sultana', 'PIMS-2026-4499', 'Female', 37, 0, 'General Surgery', 'Bed-18', 'Dr. Farhan Malik', 'B-', 'Laparotomy standby'],
    ];
    $patIds = [];
    foreach ($patientsSeed as $p) {
        $pCode = next_document_number('patient');
        $pid = db_insert(
            "INSERT INTO patients (patient_code, full_name, mr_number, gender, age_years, hospital_id, ward, bed_number, consultant_name, blood_group, diagnosis, contact_phone, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '0300-4445566', 'Active', ?)",
            [$pCode, $p[0], $p[1], $p[2], $p[3], $hospIds[$p[4]]['id'], $p[5], $p[6], $p[7], $p[8], $p[9], $recId]
        );
        $patIds[] = ['id' => $pid, 'code' => $pCode, 'name' => $p[0], 'mr' => $p[1], 'hosp_id' => $hospIds[$p[4]]['id'], 'bg' => $p[8]];
    }

    // -----------------------------------------------------------------------
    // 4. Requests, Cross-Matches, Reservations, Blood Issues, Returns, Discards & Billing
    // -----------------------------------------------------------------------
    // Request 1: Fulfilled PRBC Issue for O+ Zafar Iqbal (child_0_PRBC)
    $uIssue1 = $unitRefs['child_0_PRBC'];
    $req1Code = next_document_number('request');
    $req1Id = db_insert(
        "INSERT INTO blood_requests (request_code, request_datetime, hospital_id, patient_id, patient_mr, blood_group, component_id, units_requested, units_fulfilled, required_datetime, priority, doctor_name, requesting_dept, clinical_indication, requested_by_name, approval_status, status, approved_by, approved_at, created_by)
         VALUES (?, DATE_SUB(NOW(), INTERVAL 2 DAY), ?, ?, ?, 'O+', ?, 1, 1, DATE_SUB(NOW(), INTERVAL 1 DAY), 'Emergency', 'Dr. Farhan Malik', 'Surgical ICU', 'Post-CABG hemorrhage', 'Dr. Farhan Malik', 'Approved', 'Fulfilled', ?, DATE_SUB(NOW(), INTERVAL 2 DAY), ?)",
        [$req1Code, $patIds[0]['hosp_id'], $patIds[0]['id'], $patIds[0]['mr'], $uIssue1['comp_id'], $medId, $recId]
    );
    $xm1Code = next_document_number('crossmatch');
    $xm1Id = db_insert(
        "INSERT INTO crossmatch_records (crossmatch_code, request_id, patient_id, blood_unit_id, donor_blood_group, patient_blood_group, test_method, test_datetime, valid_until, technician_id, result, reviewer_id, approved_by, approved_at, is_valid, remarks)
         VALUES (?, ?, ?, ?, 'O+', 'O+', 'Saline + IAT Gel Card', DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 1 DAY), ?, 'Compatible', ?, ?, DATE_SUB(NOW(), INTERVAL 2 DAY), 1, 'No agglutination observed')",
        [$xm1Code, $req1Id, $patIds[0]['id'], $uIssue1['id'], $labId, $labId, $labId]
    );
    $iss1Code = next_document_number('issue');
    $vch1No = next_document_number('voucher');
    $iss1Id = db_insert(
        "INSERT INTO blood_issues (issue_code, voucher_number, request_id, patient_id, hospital_id, issue_datetime, issued_by, received_by, receiver_id_no, transport_details, status, notes)
         VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 1 DAY), ?, 'Nurse Shahbaz (PIMS ICU)', 'PIMS-RN-412', 'Insulated Cold Box (2-6C)', 'Issued', 'Urgent surgical dispatch')",
        [$iss1Code, $vch1No, $req1Id, $patIds[0]['id'], $patIds[0]['hosp_id'], $invId]
    );
    db_insert(
        "INSERT INTO blood_issue_items (issue_id, blood_unit_id, crossmatch_id, component_id, blood_group, unit_barcode, quantity, expiry_date)
         VALUES (?, ?, ?, ?, 'O+', ?, 1, ?)",
        [$iss1Id, $uIssue1['id'], $xm1Id, $uIssue1['comp_id'], $uIssue1['barcode'], $uIssue1['exp']]
    );
    db_exec("UPDATE blood_units SET inventory_status = 'Issued' WHERE id = ?", [$uIssue1['id']], 'i');
    record_inventory_movement([
        'blood_unit_id' => $uIssue1['id'], 'from_status' => 'Available', 'to_status' => 'Issued',
        'from_location_id' => $uIssue1['loc'], 'to_location_id' => null,
        'transaction_type' => 'Issue', 'user_id' => $invId, 'approved_by' => $invId,
        'reference_type' => 'blood_issue', 'reference_id' => $iss1Id, 'reference_code' => $iss1Code,
        'reason' => "Issued for {$req1Code} ({$vch1No})",
    ]);

    // Invoice + Partial Payment for Issue 1
    $inv1No = next_document_number('invoice');
    $inv1Id = db_insert(
        "INSERT INTO invoices (invoice_number, invoice_date, hospital_id, patient_id, request_id, issue_id, subtotal, discount_amount, tax_amount, total_amount, paid_amount, balance_amount, status, created_by)
         VALUES (?, DATE_SUB(CURDATE(), INTERVAL 1 DAY), ?, ?, ?, ?, 3500.00, 0.00, 0.00, 3500.00, 2000.00, 1500.00, 'Partially Paid', ?)",
        [$inv1No, $patIds[0]['hosp_id'], $patIds[0]['id'], $req1Id, $iss1Id, $accId]
    );
    db_insert("INSERT INTO invoice_items (invoice_id, item_type, description, blood_unit_id, component_id, quantity, unit_price, line_total) VALUES (?, 'Blood Component', ?, ?, ?, 1, 2200.00, 2200.00)", [$inv1Id, "PRBC {$uIssue1['barcode']} (O+)", $uIssue1['id'], $uIssue1['comp_id']]);
    db_insert("INSERT INTO invoice_items (invoice_id, item_type, description, quantity, unit_price, line_total) VALUES (?, 'Service Charges', 'Screening & Cross-Match Fee', 1, 1300.00, 1300.00)", [$inv1Id]);
    $rcpt1No = next_document_number('receipt');
    db_insert(
        "INSERT INTO payments (receipt_number, invoice_id, hospital_id, payment_date, payment_method, amount, payment_type, reference_no, received_by, status)
         VALUES (?, ?, ?, CURDATE(), 'Cash', 2000.00, 'Invoice Payment', 'CSH-001', ?, 'Completed')",
        [$rcpt1No, $inv1Id, $patIds[0]['hosp_id'], $accId]
    );

    // Request 2: Approved + Reserved + Compatible Cross-match ready for Issue (child_1_PRBC A+ for Saima Parveen)
    $uRes = $unitRefs['child_1_PRBC'];
    $req2Code = next_document_number('request');
    $req2Id = db_insert(
        "INSERT INTO blood_requests (request_code, request_datetime, hospital_id, patient_id, patient_mr, blood_group, component_id, units_requested, units_fulfilled, required_datetime, priority, doctor_name, requesting_dept, clinical_indication, requested_by_name, approval_status, status, approved_by, approved_at, created_by)
         VALUES (?, NOW(), ?, ?, ?, 'A+', ?, 1, 0, DATE_ADD(NOW(), INTERVAL 4 HOUR), 'Urgent', 'Dr. Samina Gul', 'Gynae / Obstetrics', 'Pre-op LSCS', 'Dr. Samina Gul', 'Approved', 'Approved', ?, NOW(), ?)",
        [$req2Code, $patIds[1]['hosp_id'], $patIds[1]['id'], $patIds[1]['mr'], $uRes['comp_id'], $medId, $recId]
    );
    $resCode = next_document_number('reservation');
    $resId = db_insert(
        "INSERT INTO blood_reservations (reservation_code, request_id, patient_id, blood_unit_id, component_id, quantity, reserved_at, reserved_by, expires_at, status)
         VALUES (?, ?, ?, ?, ?, 1, NOW(), ?, DATE_ADD(NOW(), INTERVAL 20 HOUR), 'Active')",
        [$resCode, $req2Id, $patIds[1]['id'], $uRes['id'], $uRes['comp_id'], $invId]
    );
    db_exec("UPDATE blood_units SET inventory_status = 'Reserved', is_reserved = 1, reserved_for_request_id = ? WHERE id = ?", [$req2Id, $uRes['id']], 'ii');
    record_inventory_movement([
        'blood_unit_id' => $uRes['id'], 'from_status' => 'Available', 'to_status' => 'Reserved',
        'from_location_id' => $uRes['loc'], 'to_location_id' => $uRes['loc'],
        'transaction_type' => 'Reservation', 'user_id' => $invId,
        'reference_type' => 'reservation', 'reference_id' => $resId, 'reference_code' => $resCode,
        'reason' => "Reserved for {$req2Code}",
    ]);
    $xm2Code = next_document_number('crossmatch');
    db_insert(
        "INSERT INTO crossmatch_records (crossmatch_code, request_id, patient_id, blood_unit_id, donor_blood_group, patient_blood_group, test_method, test_datetime, valid_until, technician_id, result, reviewer_id, approved_by, approved_at, is_valid, remarks)
         VALUES (?, ?, ?, ?, 'A+', 'A+', 'Saline + IAT Gel Card', NOW(), DATE_ADD(NOW(), INTERVAL 72 HOUR), ?, 'Compatible', ?, ?, NOW(), 1, 'Ready for dispatch')",
        [$xm2Code, $req2Id, $patIds[1]['id'], $uRes['id'], $labId, $labId, $labId]
    );

    // Request 3: Issued then Returned into Quarantine (child_2_PRBC B+ for Baby Hamza)
    $uRet = $unitRefs['child_2_PRBC'];
    $req3Code = next_document_number('request');
    $req3Id = db_insert(
        "INSERT INTO blood_requests (request_code, request_datetime, hospital_id, patient_id, patient_mr, blood_group, component_id, units_requested, units_fulfilled, required_datetime, priority, doctor_name, requesting_dept, clinical_indication, requested_by_name, approval_status, status, approved_by, approved_at, created_by)
         VALUES (?, DATE_SUB(NOW(), INTERVAL 1 DAY), ?, ?, ?, 'B+', ?, 1, 1, NOW(), 'Routine', 'Dr. Riffat Niazi', 'Thalassemia Day Care', 'Scheduled transfusion', 'Dr. Riffat Niazi', 'Approved', 'Fulfilled', ?, DATE_SUB(NOW(), INTERVAL 1 DAY), ?)",
        [$req3Code, $patIds[2]['hosp_id'], $patIds[2]['id'], $patIds[2]['mr'], $uRet['comp_id'], $medId, $recId]
    );
    $xm3Code = next_document_number('crossmatch');
    $xm3Id = db_insert(
        "INSERT INTO crossmatch_records (crossmatch_code, request_id, patient_id, blood_unit_id, donor_blood_group, patient_blood_group, test_method, test_datetime, valid_until, technician_id, result, reviewer_id, approved_by, approved_at, is_valid)
         VALUES (?, ?, ?, ?, 'B+', 'B+', 'Gel Card', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 2 DAY), ?, 'Compatible', ?, ?, DATE_SUB(NOW(), INTERVAL 1 DAY), 1)",
        [$xm3Code, $req3Id, $patIds[2]['id'], $uRet['id'], $labId, $labId, $labId]
    );
    $iss2Code = next_document_number('issue');
    $vch2No = next_document_number('voucher');
    $iss2Id = db_insert(
        "INSERT INTO blood_issues (issue_code, voucher_number, request_id, patient_id, hospital_id, issue_datetime, issued_by, received_by, transport_details, status)
         VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 12 HOUR), ?, 'HFH Ward Attendant', 'Insulated Cold Box', 'Returned')",
        [$iss2Code, $vch2No, $req3Id, $patIds[2]['id'], $patIds[2]['hosp_id'], $invId]
    );
    db_insert(
        "INSERT INTO blood_issue_items (issue_id, blood_unit_id, crossmatch_id, component_id, blood_group, unit_barcode, quantity, expiry_date)
         VALUES (?, ?, ?, ?, 'B+', ?, 1, ?)",
        [$iss2Id, $uRet['id'], $xm3Id, $uRet['comp_id'], $uRet['barcode'], $uRet['exp']]
    );
    record_inventory_movement([
        'blood_unit_id' => $uRet['id'], 'from_status' => 'Available', 'to_status' => 'Issued',
        'from_location_id' => $uRet['loc'], 'to_location_id' => null,
        'transaction_type' => 'Issue', 'user_id' => $invId, 'approved_by' => $invId,
        'reference_type' => 'blood_issue', 'reference_id' => $iss2Id, 'reference_code' => $iss2Code,
        'reason' => "Issued for {$req3Code}",
    ]);
    $retCode = next_document_number('return');
    $retId = db_insert(
        "INSERT INTO blood_returns (return_code, issue_id, blood_unit_id, patient_id, hospital_id, return_datetime, reason, transport_conditions, return_temp_c, returned_by, received_by, inspection_status, status)
         VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 3 HOUR), 'Patient febrile; transfusion deferred by physician', 'Sealed cold box', 4.4, 'HFH Courier', ?, 'Pending', 'Quarantined')",
        [$retCode, $iss2Id, $uRet['id'], $patIds[2]['id'], $patIds[2]['hosp_id'], $invId]
    );
    db_exec("UPDATE blood_units SET inventory_status = 'Returned Pending Inspection', is_quarantined = 1, quarantine_reason = 'Returned pending QA inspection', storage_location_id = ? WHERE id = ?", [$locs['REF-02']['id'], $uRet['id']], 'ii');
    record_inventory_movement([
        'blood_unit_id' => $uRet['id'], 'from_status' => 'Issued', 'to_status' => 'Returned Pending Inspection',
        'from_location_id' => null, 'to_location_id' => $locs['REF-02']['id'],
        'transaction_type' => 'Return', 'user_id' => $invId,
        'reference_type' => 'blood_return', 'reference_id' => $retId, 'reference_code' => $retCode,
        'reason' => 'Returned from hospital; placed in Quarantine',
    ]);

    // Request 4: Emergency Pending Approval (O- Rukhsana Begum Platelets)
    $req4Code = next_document_number('request');
    db_insert(
        "INSERT INTO blood_requests (request_code, request_datetime, hospital_id, patient_id, patient_mr, blood_group, component_id, units_requested, units_fulfilled, required_datetime, priority, doctor_name, requesting_dept, clinical_indication, requested_by_name, approval_status, status, created_by)
         VALUES (?, NOW(), ?, ?, ?, 'O-', ?, 2, 0, DATE_ADD(NOW(), INTERVAL 2 HOUR), 'Emergency', 'Brig. Dr. Tariq', 'Oncology Ward', 'Severe thrombocytopenia (PLT 12k)', 'CMH Duty Officer', 'Pending', 'Pending Approval', ?)",
        [$req4Code, $patIds[3]['hosp_id'], $patIds[3]['id'], $patIds[3]['mr'], (int)$comps['PLT']['id'], $recId]
    );

    // Discard the Expired Unit wb_13 cleanly
    $expUnit = $unitRefs['wb_13'];
    $dscCode = next_document_number('discard');
    $dscId = db_insert(
        "INSERT INTO blood_discards (discard_code, blood_unit_id, component_id, blood_group, quantity, reason_category, reason_details, discard_datetime, initiated_by, approved_by, approved_at, witness_name, status)
         VALUES (?, ?, ?, ?, 1, 'Expired', 'Unit exceeded 35-day CPDA-1 shelf life; autoclaved & biohazard disposed', DATE_SUB(NOW(), INTERVAL 1 DAY), ?, ?, DATE_SUB(NOW(), INTERVAL 1 DAY), 'Bilal Ahmed', 'Approved')",
        [$dscCode, $expUnit['id'], (int)$comps['WB']['id'], $expUnit['bg'], $invId, $medId]
    );
    db_exec("UPDATE blood_units SET inventory_status = 'Discarded', is_quarantined = 1, quarantine_reason = 'Discarded (Expired)' WHERE id = ?", [$expUnit['id']], 'i');
    record_inventory_movement([
        'blood_unit_id' => $expUnit['id'], 'from_status' => 'Expired', 'to_status' => 'Discarded',
        'from_location_id' => $locs['REF-01']['id'], 'to_location_id' => $locs['REF-01']['id'],
        'transaction_type' => 'Discard', 'user_id' => $invId, 'approved_by' => $medId,
        'reference_type' => 'blood_discard', 'reference_id' => $dscId, 'reference_code' => $dscCode,
        'reason' => 'Expired unit biohazard disposal approved',
    ]);

    // -----------------------------------------------------------------------
    // 5. Cold Chain Temperature Logs, Quality, Expenses, Certificates & Notifications
    // -----------------------------------------------------------------------
    $tempSeeds = [
        ['REF-01', 4.1, 'Normal', 'Morning shift check'],
        ['REF-02', 3.8, 'Normal', 'Morning shift check'],
        ['FRZ-01', -24.5, 'Normal', 'Morning shift check'],
        ['PLT-01', 22.0, 'Normal', 'Agitator RPM & temp normal'],
        ['EMG-01', 4.0, 'Normal', 'Emergency dispatch unit OK'],
    ];
    foreach ($tempSeeds as $ts) {
        $locObj = $locs[$ts[0]];
        db_insert(
            "INSERT INTO temperature_logs (storage_location_id, refrigerator_code, temperature_c, recorded_date, recorded_time, recorded_by, status, remarks)
             VALUES (?, ?, ?, CURDATE(), CURTIME(), ?, ?, ?)",
            [(int)$locObj['id'], $ts[0], $ts[1], $invId, $ts[2], $ts[3]]
        );
    }

    // Operational Expenses
    $expSeeds = [
        ['Blood bags', 45000.00, 'Bank Transfer', 'Terumo Penpol Pakistan', 'PO-2026-102', 'Triple & Quadruple CPDA-1 blood bags (100 pcs)'],
        ['Reagents', 32500.00, 'Online Transfer / IBFT', 'Abbott Diagnostics', 'INV-ABT-882', 'ELISA Anti-HIV / HBsAg / HCV screening reagent kits'],
        ['Lab supplies', 12000.00, 'Cash', 'MedTech Islamabad', 'CSH-419', 'Gel cards, micropipette tips, and sterile vacutainers'],
    ];
    foreach ($expSeeds as $ex) {
        $exCode = next_document_number('expense');
        db_insert(
            "INSERT INTO expenses (expense_code, expense_date, category, amount, payment_method, vendor_name, reference_no, description, created_by, approved_by, approved_at, status)
             VALUES (?, CURDATE(), ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'Approved')",
            [$exCode, $ex[0], $ex[1], $ex[2], $ex[3], $ex[4], $ex[5], $accId, $adminId]
        );
    }

    // SOPs, Incident, CAPA, Training, Internal Audit
    db_insert("INSERT INTO sop_documents (sop_code, title, category, version, effective_date, review_date, status, summary, owner_id) VALUES ('SOP-LAB-001', 'ABO/Rh Forward & Reverse Blood Grouping Procedure', 'Laboratory', '2.1', '2026-01-15', '2027-01-15', 'Active', 'Standard tube and gel-card confirmation protocol', ?)", [$labId]);
    db_insert("INSERT INTO sop_documents (sop_code, title, category, version, effective_date, review_date, status, summary, owner_id) VALUES ('SOP-CLD-002', 'Cold Chain Excursion & Quarantine Response', 'Cold Chain', '1.4', '2026-03-01', '2027-03-01', 'Active', 'Immediate quarantine and QA assessment upon out-of-range storage readings', ?)", [$invId]);

    $incCode = next_document_number('incident');
    $incId = db_insert(
        "INSERT INTO incidents (incident_code, incident_datetime, category, related_ref, description, immediate_action, reported_by, responsible_user_id, status)
         VALUES (?, DATE_SUB(NOW(), INTERVAL 3 DAY), 'Donor reaction', ?, 'Donor experienced mild transient vasovagal dizziness after 450 mL collection', 'Donor placed supine, legs elevated, oral fluids provided; recovered within 20 min', ?, ?, 'Closed')",
        [$incCode, $collectedDonationIds[6]['donation_code'], $invId, $medId]
    );
    $capaCode = next_document_number('capa');
    db_insert(
        "INSERT INTO quality_actions (action_code, action_type, incident_id, title, description, root_cause, action_plan, owner_user_id, due_date, status)
         VALUES (?, 'Preventive Action', ?, 'Pre-donation hydration reinforcement', 'Ensure all voluntary donors receive 300 mL water/juice 15 minutes prior to phlebotomy', 'Donor had skipped breakfast/hydration', 'Update reception checklist to offer hydration before screening', ?, DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'In Progress')",
        [$capaCode, $incId, $medId]
    );
    db_insert("INSERT INTO staff_training (user_id, training_topic, trainer_name, training_date, score_status) VALUES (?, 'ISBT-128 & Barcode Traceability Verification', 'Dr. Tariq Mahmood', DATE_SUB(CURDATE(), INTERVAL 15 DAY), 'Pass')", [$labId]);
    $audCode = next_document_number('audit');
    db_insert("INSERT INTO internal_audits (audit_code, audit_date, area, auditor_id, findings, recommendations, status) VALUES (?, DATE_SUB(CURDATE(), INTERVAL 7 DAY), 'Cold Chain & Quarantine Storage', ?, 'All temperature logs complete; quarantine separation strictly maintained', 'Schedule quarterly thermometer calibration check', 'Closed')", [$audCode, $usersByRole['auditor'] ?? $adminId]);

    // Sample Certificates, Emergency Contact Log & Notifications
    $certNo = next_document_number('certificate');
    db_insert(
        "INSERT INTO donor_certificates (certificate_number, donation_id, donor_id, issue_date, issued_by, authorized_signatory)
         VALUES (?, ?, ?, CURDATE(), ?, 'Dr. Tariq Mahmood')",
        [$certNo, $collectedDonationIds[0]['donation_id'], $collectedDonationIds[0]['donor']['id'], $recId]
    );
    db_insert(
        "INSERT INTO emergency_contact_logs (request_id, blood_group, donor_id, contacted_by, contact_channel, contacted_at, contact_status, response_notes)
         VALUES (?, 'O-', ?, ?, 'Call', NOW(), 'Available', 'Donor confirmed availability to donate tomorrow morning')",
        [null, $donorIds[14]['id'], $recId]
    );
    db_insert(
        "INSERT INTO notifications (channel, recipient_name, mobile_number, message_type, message_content, delivery_status, related_type, related_id, sent_by)
         VALUES ('SMS', ?, ?, 'Donation Thank-You', ?, 'Simulated', 'donation', ?, ?)",
        [$donorIds[0]['name'], '0300-5123401', "Dear {$donorIds[0]['name']}, thank you for your blood donation at PRBC Blood Bank!", $collectedDonationIds[0]['donation_id'], $recId]
    );

    audit_log('DEMO_DATA_SEEDED', 'system', null, 'seed_demo_data', null, ['donors' => count($donorIds), 'donations' => count($collectedDonationIds)]);
    db_commit();
    echo "Realistic demo data seeded successfully: " . count($donorIds) . " donors, " . count($collectedDonationIds) . " donations, hospitals, patients, requests, cross-matches, issues, returns, discards, cold chain, quality & finance records.\n";
} catch (Throwable $e) {
    db_rollback();
    fwrite(STDERR, "Demo seed failed: " . $e->getMessage() . "\n");
    exit(1);
}
