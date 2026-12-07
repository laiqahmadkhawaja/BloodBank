<?php
/**
 * Streamlined Blood Bank Operations Helpers (Simple/Direct Mode)
 * Automates Simple vs ELISA screening steps, bulk stock purchases, direct issue/sales,
 * backend rates, and printable report + consent configuration using the core schema.
 */

function bbms_simple_defaults_ensure(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $defaults = [
        [
            'screening',
            'screening_simple_steps',
            json_encode([
                'ABO & Rh Blood Grouping (Slide/Tube)',
                'HBsAg (Rapid ICT)',
                'Anti-HCV (Rapid ICT)',
                'HIV I & II (Rapid ICT)',
                'Syphilis / VDRL (Rapid)',
                'Malaria Parasite (ICT)',
            ]),
            'json',
            'Simple Screening Steps',
            'Automated test steps applied when Simple Screening (Rapid/ICT) is selected',
        ],
        [
            'screening',
            'screening_elisa_steps',
            json_encode([
                'ABO & Rh Forward/Reverse Grouping',
                'HBsAg (ELISA)',
                'Anti-HCV (ELISA)',
                'HIV I & II (ELISA)',
                'Syphilis (TPHA / ELISA)',
                'Malaria Parasite (ELISA / Microscopy)',
            ]),
            'json',
            'ELISA Screening Steps',
            'Automated test steps applied when ELISA Screening is selected',
        ],
        [
            'billing',
            'screening_simple_rate',
            '1500',
            'float',
            'Simple Screening Fee',
            'Additional screening charge added when unit is screened with Simple Screening',
        ],
        [
            'billing',
            'screening_elisa_rate',
            '3000',
            'float',
            'ELISA Screening Fee',
            'Additional screening charge added when unit is screened with ELISA',
        ],
        [
            'reports',
            'transfusion_consent_instructions',
            "1. Verify patient name, blood group, blood bag number, and expiry date before starting transfusion.\n2. Inspect blood bag for leaks, discoloration, or clots; do not transfuse if abnormal.\n3. Transfuse through a standard sterile blood administration filter set within 30 minutes of issue.\n4. Monitor vital signs (BP, pulse, temperature) before transfusion, after 15 minutes, and at completion.\n5. Stop transfusion immediately and inform the physician if fever, chills, itching, rash, or dyspnea occurs.\n6. I confirm that transfusion risks & instructions have been explained to me, and I consent to transfuse the above unit(s).",
            'text',
            'Transfusion Instructions & Consent Text',
            'Printed at the bottom of Blood Issue Report & Consent Form',
        ],
        [
            'reports',
            'report_center_title',
            'LIFE LINE BLOOD BANK',
            'string',
            'Report Center Title',
            'Main title printed at top of Cross Match Report',
        ],
        [
            'reports',
            'report_center_subtitle',
            '24/7 Blood Bank Service Provider',
            'string',
            'Report Center Subtitle',
            'Subtitle printed below center title',
        ],
        [
            'reports',
            'report_title',
            'CROSS MATCH REPORT',
            'string',
            'Report Document Title',
            'Report heading (e.g. CROSS MATCH REPORT / COMPATIBILITY CARD)',
        ],
        [
            'reports',
            'report_compatibility_note',
            'ISSUE ONE PINT OF F.W.B AFTER GROUPING AND SCREENING WITH CROSS MATCH COMPATIBLE.',
            'string',
            'Report Compatibility Statement',
            'Statement printed below screening tests',
        ],
        [
            'reports',
            'report_signatory_left_name',
            'Mrs. Aqsa Sohail',
            'string',
            'Left Signatory Name',
            'Consultant Biochemist name on report',
        ],
        [
            'reports',
            'report_signatory_left_title',
            'Consultant Biochemist',
            'string',
            'Left Signatory Title',
            'Title printed under left signatory',
        ],
        [
            'reports',
            'report_signatory_right_name',
            'Dr. Mulazim Hussain Bokhari',
            'string',
            'Right Signatory Name',
            'Consultant Pathologist name on report',
        ],
        [
            'reports',
            'report_signatory_right_title',
            'M.B.B.S; M.PHIL | Consultant Pathologist',
            'string',
            'Right Signatory Title',
            'Qualification & title under right signatory',
        ],
        [
            'reports',
            'report_footer_address',
            'Address: LIFE LINE Blood Bank Center Opposite Main Gate DHQ Near Munir Chowk Gujranwala | Ph: 055-3947645 | Mob: 0301-7972669',
            'string',
            'Report Footer Address & Phones',
            'Address and phone numbers at bottom of report card',
        ],
    ];

    $hasNew = false;
    foreach ($defaults as $d) {
        $exists = db_fetch_val("SELECT id FROM system_settings WHERE setting_key = ?", [$d[1]]);
        if (!$exists) {
            db_exec(
                "INSERT IGNORE INTO system_settings (setting_group, setting_key, setting_value, value_type, label, description) VALUES (?, ?, ?, ?, ?, ?)",
                $d
            );
            $hasNew = true;
        }
    }
    if ($hasNew) {
        load_settings(true);
    }

    // Ensure 'Due' payment option exists in dynamic payment_method lookups
    $dueExists = db_fetch_val("SELECT id FROM dynamic_lookup_items WHERE lookup_group = 'payment_method' AND item_code = 'DUE'");
    if (!$dueExists) {
        db_exec(
            "INSERT IGNORE INTO dynamic_lookup_items (lookup_group, item_code, item_label, meta_json, sort_order, is_active, is_deleted)
             VALUES ('payment_method', 'DUE', 'Due', NULL, 5, 1, 0)"
        );
    }

    // Switch legacy 'd M Y' to routine Pakistani DD/MM/YYYY ('d/m/Y') automatically
    $curDateFmt = (string)setting('date_format', 'd/m/Y');
    if ($curDateFmt === 'd M Y') {
        db_exec("UPDATE system_settings SET setting_value = 'd/m/Y' WHERE setting_key = 'date_format' AND setting_value = 'd M Y'");
        db_exec("UPDATE system_settings SET setting_value = 'd/m/Y h:i A' WHERE setting_key = 'datetime_format' AND setting_value = 'd M Y h:i A'");
        load_settings(true);
    }
}

function bbms_get_screening_methods(): array
{
    bbms_simple_defaults_ensure();
    $simpleSteps = setting('screening_simple_steps', []);
    if (!is_array($simpleSteps) || empty($simpleSteps)) {
        $simpleSteps = ['ABO/Rh Grouping', 'HBsAg (Rapid ICT)', 'Anti-HCV (Rapid ICT)', 'HIV I & II (Rapid ICT)', 'Syphilis (Rapid)', 'Malaria (ICT)'];
    }
    $elisaSteps = setting('screening_elisa_steps', []);
    if (!is_array($elisaSteps) || empty($elisaSteps)) {
        $elisaSteps = ['ABO/Rh Forward/Reverse', 'HBsAg (ELISA)', 'Anti-HCV (ELISA)', 'HIV I & II (ELISA)', 'Syphilis (TPHA/ELISA)', 'Malaria (ELISA)'];
    }
    return [
        'simple' => [
            'key' => 'simple',
            'label' => 'Simple Screening (Rapid / ICT)',
            'short' => 'Simple Screening',
            'method_kit' => 'Simple Screening (Rapid/ICT)',
            'rate' => (float)setting('screening_simple_rate', 1500),
            'steps' => array_values(array_filter(array_map('trim', $simpleSteps))),
        ],
        'elisa' => [
            'key' => 'elisa',
            'label' => 'ELISA Screening (Automated Panel)',
            'short' => 'ELISA Screening',
            'method_kit' => 'ELISA Screening',
            'rate' => (float)setting('screening_elisa_rate', 3000),
            'steps' => array_values(array_filter(array_map('trim', $elisaSteps))),
        ],
    ];
}

function bbms_get_main_available_location_id(): int
{
    $loc = db_fetch_one("SELECT id FROM storage_locations WHERE is_deleted = 0 AND is_active = 1 AND storage_type LIKE '%Refrigerator%' ORDER BY id ASC LIMIT 1")
        ?: db_fetch_one("SELECT id FROM storage_locations WHERE is_deleted = 0 AND is_active = 1 AND storage_type NOT LIKE '%Quarantine%' ORDER BY id ASC LIMIT 1")
        ?: db_fetch_one("SELECT id FROM storage_locations WHERE is_deleted = 0 ORDER BY id ASC LIMIT 1");
    return (int)($loc['id'] ?? 1);
}

function bbms_get_or_create_walkin_hospital(): int
{
    $row = db_fetch_one("SELECT id FROM hospitals WHERE hospital_code = 'HOSP-WALKIN' AND is_deleted = 0 LIMIT 1");
    if ($row) {
        return (int)$row['id'];
    }
    $first = db_fetch_one("SELECT id FROM hospitals WHERE hospital_name LIKE '%Walk-in%' AND is_deleted = 0 LIMIT 1");
    if ($first) {
        return (int)$first['id'];
    }
    return db_insert(
        "INSERT INTO hospitals (hospital_code, hospital_name, hospital_type, address, city, contact_person, contact_phone, status, notes)
         VALUES ('HOSP-WALKIN', 'Walk-In / Direct Patient Sale', 'Direct Counter', 'Main Blood Bank Counter', 'Local', 'Counter Staff', '0000-0000000', 'Active', 'System default for direct walk-in patients and sales')"
    );
}

function bbms_get_or_create_custom_hospital(string $hospitalName): int
{
    $name = trim($hospitalName);
    if ($name === '') {
        return bbms_get_or_create_walkin_hospital();
    }
    $existing = db_fetch_one(
        "SELECT id FROM hospitals WHERE is_deleted = 0 AND LOWER(hospital_name) = LOWER(?) LIMIT 1",
        [$name]
    );
    if ($existing) {
        return (int)$existing['id'];
    }
    $code = next_document_number('hospital');
    $uid = (int)(current_user()['id'] ?? 1);
    return db_insert(
        "INSERT INTO hospitals (hospital_code, hospital_name, hospital_type, address, city, contact_person, contact_phone, status, notes, created_by)
         VALUES (?, ?, 'Other', 'Custom Entered Hospital', 'Local', 'Hospital Staff', '0000-0000000', 'Active', 'Added via Quick Issue custom hospital entry', ?)",
        [$code, $name, $uid]
    );
}

function bbms_get_or_create_purchase_donor(string $supplierName = 'External Blood Bank Purchase'): int
{
    $supplierName = trim($supplierName) !== '' ? trim($supplierName) : 'External Blood Bank Purchase';
    $row = db_fetch_one(
        "SELECT id FROM donors WHERE is_deleted = 0 AND donor_type = 'External Purchase' AND full_name = ? LIMIT 1",
        [$supplierName]
    );
    if ($row) {
        return (int)$row['id'];
    }
    $code = next_document_number('donor');
    $uid = (int)(current_user()['id'] ?? 1);
    return db_insert(
        "INSERT INTO donors (donor_code, full_name, gender, dob, mobile, address, city, blood_group, donor_type, registration_date, status, contact_permission, consent_signed, consent_date, notes, created_by)
         VALUES (?, ?, 'Other', '1990-01-01', ?, 'External Blood Supplier', 'Local', 'O+', 'External Purchase', CURDATE(), 'Active', 0, 1, NOW(), 'System supplier record for bulk blood stock purchases', ?)",
        [$code, $supplierName, 'SUP-' . substr(md5($supplierName), 0, 8), $uid]
    );
}

function bbms_apply_unit_screening_steps(int $unitId, string $bagCode, string $bloodGroup, string $methodKey, string $outcome = 'Non-Reactive', ?int $uid = null): array
{
    $methods = bbms_get_screening_methods();
    $method = $methods[$methodKey] ?? $methods['simple'];
    $uid = $uid ?: (int)(current_user()['id'] ?? 1);
    $isClear = ($outcome === 'Non-Reactive');
    $abo = preg_replace('/[+-]/', '', $bloodGroup);
    $rh = str_ends_with($bloodGroup, '-') ? 'Negative' : 'Positive';
    $sampleId = 'SMP-' . $bagCode;

    // 1. Confirm Blood Group
    db_insert(
        "INSERT INTO blood_group_tests (blood_unit_id, sample_id, forward_grouping, reverse_grouping, abo_group, rh_factor, confirmatory_result, status, tested_by, tested_at, approved_by, approved_at, remarks)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'Confirmed', ?, NOW(), ?, NOW(), ?)",
        [$unitId, $sampleId, $bloodGroup, $bloodGroup, $abo, $rh, $bloodGroup, $uid, $uid, 'Auto-verified via ' . $method['short']]
    );

    // 2. Apply every configured step for the selected screening method
    foreach ($method['steps'] as $idx => $stepLabel) {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', substr($stepLabel, 0, 24))) . '_' . ($idx + 1);
        db_insert(
            "INSERT INTO blood_unit_tests (blood_unit_id, test_code, test_name, sample_id, method_kit, result, is_mandatory, tested_by, tested_at, reviewed_by, reviewed_at, remarks)
             VALUES (?, ?, ?, ?, ?, ?, 1, ?, NOW(), ?, NOW(), ?)",
            [$unitId, $code, $stepLabel, $sampleId, $method['method_kit'], ($isClear ? 'Non-Reactive' : 'Reactive'), $uid, $uid, $method['label']]
        );
    }

    $mainLocId = bbms_get_main_available_location_id();
    if ($isClear) {
        db_exec(
            "UPDATE blood_units
             SET confirmed_blood_group = ?, abo_group = ?, rh_factor = ?, group_status = 'Confirmed',
                 testing_status = 'Approved', processing_status = 'Not Applicable',
                 inventory_status = 'Available', storage_location_id = ?, is_quarantined = 0, quarantine_reason = NULL,
                 notes = CONCAT(COALESCE(notes, ''), ?)
             WHERE id = ?",
            [$bloodGroup, $abo, $rh, $mainLocId, ' [Method: ' . $method['short'] . ']', $unitId]
        );
    } else {
        db_exec(
            "UPDATE blood_units
             SET confirmed_blood_group = ?, abo_group = ?, rh_factor = ?, group_status = 'Confirmed',
                 testing_status = 'Blocked', processing_status = 'Not Applicable',
                 inventory_status = 'Quarantine', is_quarantined = 1, quarantine_reason = ?,
                 notes = CONCAT(COALESCE(notes, ''), ?)
             WHERE id = ?",
            [$bloodGroup, $abo, $rh, 'Reactive during ' . $method['short'], ' [Method: ' . $method['short'] . ' - REACTIVE]', $unitId]
        );
    }

    return $method;
}

function bbms_unit_screening_method(int $unitId): string
{
    $kit = (string)db_fetch_val("SELECT method_kit FROM blood_unit_tests WHERE blood_unit_id = ? ORDER BY id ASC LIMIT 1", [$unitId], 'i');
    if (stripos($kit, 'ELISA') !== false) {
        return 'ELISA';
    }
    if (stripos($kit, 'Simple') !== false || stripos($kit, 'Rapid') !== false || stripos($kit, 'ICT') !== false) {
        return 'Simple';
    }
    $notes = (string)db_fetch_val("SELECT notes FROM blood_units WHERE id = ?", [$unitId], 'i');
    return stripos($notes, 'ELISA') !== false ? 'ELISA' : 'Simple';
}

function bbms_calculate_unit_sale_price(array $unit): float
{
    bbms_simple_defaults_ensure();
    $basePrice = (float)($unit['default_price'] ?? 0);
    $method = bbms_unit_screening_method((int)$unit['id']);
    $scrRate = $method === 'ELISA'
        ? (float)setting('screening_elisa_rate', 3000)
        : (float)setting('screening_simple_rate', 1500);
    return $basePrice + $scrRate;
}
