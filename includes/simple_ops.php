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

/**
 * Deterministic key linking repeat invoices for the same Buyer/Party even across separate patient rows.
 */
function bbms_party_key_from_row(string $name, ?string $phone, int $hospitalId): string
{
    $normName = strtolower(trim(preg_replace('/\s+/', ' ', $name)));
    $normPhone = preg_replace('/[^0-9]/', '', (string)$phone);
    if ($normName === '') {
        return 'H:' . $hospitalId;
    }
    if ($normPhone !== '') {
        return 'NP:' . $normName . '|' . $normPhone;
    }
    return 'NH:' . $normName . '|H' . $hospitalId;
}

/**
 * Fetch all active sales invoices with patient, hospital, and bag summaries (ONLY_FULL_GROUP_BY safe).
 */
function bbms_fetch_all_sales_invoices(): array
{
    return db_fetch_all(
        "SELECT inv.id AS invoice_id, inv.invoice_number, inv.invoice_date, inv.hospital_id, inv.patient_id,
                inv.issue_id, inv.subtotal, inv.discount_amount, inv.total_amount, inv.paid_amount, inv.balance_amount,
                inv.status, inv.notes,
                h.hospital_code, h.hospital_name,
                p.patient_code, p.full_name AS patient_name, p.contact_phone, p.blood_group AS patient_bg,
                bi.issue_code, bi.voucher_number, bi.issue_datetime, bi.received_by,
                COALESCE((SELECT GROUP_CONCAT(CONCAT(bii.unit_barcode, ' (', bii.blood_group, ')') SEPARATOR ', ')
                          FROM blood_issue_items bii WHERE bii.issue_id = bi.id), '') AS bags_list
         FROM invoices inv
         INNER JOIN hospitals h ON h.id = inv.hospital_id
         LEFT JOIN patients p ON p.id = inv.patient_id
         LEFT JOIN blood_issues bi ON bi.id = inv.issue_id
         WHERE inv.is_deleted = 0 AND inv.status != 'Voided'
         ORDER BY inv.invoice_date DESC, inv.id DESC"
    );
}

/**
 * Group receivable sales invoices into Party Khatas ('buyer' or 'hospital').
 */
function bbms_get_receivable_khatas(string $mode = 'buyer', bool $onlyWithDue = false): array
{
    $rows = bbms_fetch_all_sales_invoices();
    $groups = [];
    foreach ($rows as $r) {
        $hospId = (int)$r['hospital_id'];
        if ($mode === 'hospital') {
            $key = (string)$hospId;
            $displayName = (string)$r['hospital_name'];
            $subLabel = (string)$r['hospital_code'];
            $code = (string)$r['hospital_code'];
        } else {
            $pName = trim((string)($r['patient_name'] ?: $r['hospital_name']));
            $key = bbms_party_key_from_row($pName, $r['contact_phone'] ?? '', $hospId);
            $displayName = $pName;
            $subLabel = (string)$r['hospital_name'];
            $code = (string)($r['patient_code'] ?: '');
        }
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'key' => $key,
                'mode' => $mode,
                'name' => $displayName,
                'sub_label' => $subLabel,
                'phone' => trim((string)($r['contact_phone'] ?? '')),
                'hospital_id' => $hospId,
                'hospital_name' => (string)$r['hospital_name'],
                'codes' => [],
                'patient_ids' => [],
                'bill_count' => 0,
                'due_bill_count' => 0,
                'total_amount' => 0.0,
                'paid_amount' => 0.0,
                'balance_amount' => 0.0,
                'last_date' => $r['invoice_date'],
                'invoices' => [],
            ];
        }
        $g = &$groups[$key];
        if ($code !== '' && !in_array($code, $g['codes'], true)) {
            $g['codes'][] = $code;
        }
        if (!empty($r['patient_id']) && !in_array((int)$r['patient_id'], $g['patient_ids'], true)) {
            $g['patient_ids'][] = (int)$r['patient_id'];
        }
        if ($g['phone'] === '' && !empty($r['contact_phone'])) {
            $g['phone'] = trim((string)$r['contact_phone']);
        }
        $g['bill_count']++;
        if (in_array($r['status'], ['Unpaid', 'Partially Paid'], true) && (float)$r['balance_amount'] > 0) {
            $g['due_bill_count']++;
        }
        $g['total_amount'] += (float)$r['total_amount'];
        $g['paid_amount'] += (float)$r['paid_amount'];
        $g['balance_amount'] += (float)$r['balance_amount'];
        if ($r['invoice_date'] > $g['last_date']) {
            $g['last_date'] = $r['invoice_date'];
        }
        $g['invoices'][] = $r;
        unset($g);
    }

    if ($onlyWithDue) {
        $groups = array_filter($groups, fn($g) => $g['balance_amount'] > 0.009);
    }

    usort($groups, function ($a, $b) {
        $balCmp = $b['balance_amount'] <=> $a['balance_amount'];
        if ($balCmp !== 0) {
            return $balCmp;
        }
        return strcmp((string)$b['last_date'], (string)$a['last_date']);
    });
    return array_values($groups);
}

/**
 * Find an existing patient/party record to prevent duplicate Khata entries when requested.
 */
function bbms_find_matching_party_patient(string $name, string $phone, int $hospitalId, bool $allowHospitalMatch): ?array
{
    $normName = strtolower(trim(preg_replace('/\s+/', ' ', $name)));
    if ($normName === '') {
        return null;
    }
    $normPhone = preg_replace('/[^0-9]/', '', $phone);
    $candidates = db_fetch_all(
        "SELECT * FROM patients WHERE is_deleted = 0 AND LOWER(TRIM(full_name)) = ? ORDER BY id ASC",
        [$normName]
    );
    foreach ($candidates as $c) {
        $cPhone = preg_replace('/[^0-9]/', '', (string)($c['contact_phone'] ?? ''));
        if ($normPhone !== '' && $cPhone !== '' && $normPhone === $cPhone) {
            return $c;
        }
        if ($allowHospitalMatch && $normPhone === '' && (int)($c['hospital_id'] ?? 0) === $hospitalId) {
            return $c;
        }
    }
    return null;
}

/**
 * Apply a single lump-sum payment across all open invoices of a Party Khata (oldest bill first / FIFO).
 */
function bbms_collect_khata_lumpsum(
    string $mode,
    string $key,
    float $amount,
    string $paymentMethod,
    string $payDate,
    string $referenceNo,
    string $notes,
    int $uid
): array {
    $amount = round($amount, 2);
    if ($amount <= 0) {
        throw new RuntimeException('Payment amount must be greater than zero.');
    }
    if (stripos($paymentMethod, 'Due') !== false) {
        $paymentMethod = 'Cash';
    }
    $parsedDate = bbms_parse_date($payDate, date('Y-m-d')) ?: date('Y-m-d');

    $khatas = bbms_get_receivable_khatas($mode, false);
    $target = null;
    foreach ($khatas as $k) {
        if ($k['key'] === $key) {
            $target = $k;
            break;
        }
    }
    if (!$target) {
        throw new RuntimeException('Selected Party Khata was not found.');
    }

    $invIds = array_map(fn($inv) => (int)$inv['invoice_id'], $target['invoices']);
    if (empty($invIds)) {
        throw new RuntimeException('No invoices found for this Party.');
    }

    db_begin();
    try {
        $placeholders = implode(',', array_fill(0, count($invIds), '?'));
        $openInvoices = db_fetch_all(
            "SELECT * FROM invoices
             WHERE id IN ({$placeholders}) AND is_deleted = 0 AND status IN ('Unpaid','Partially Paid') AND balance_amount > 0
             ORDER BY invoice_date ASC, id ASC FOR UPDATE",
            $invIds
        );

        $totalOpen = 0.0;
        foreach ($openInvoices as $oi) {
            $totalOpen += (float)$oi['balance_amount'];
        }
        $totalOpen = round($totalOpen, 2);
        if ($totalOpen <= 0.009) {
            throw new RuntimeException('No due balance remaining for ' . $target['name'] . '.');
        }
        if ($amount > $totalOpen + 0.01) {
            throw new RuntimeException('Payment (' . format_money($amount) . ') cannot exceed total remaining Khata balance (' . format_money($totalOpen) . ').');
        }

        $remainingToApply = min($amount, $totalOpen);
        $receipts = [];
        $settledCount = 0;
        $batchRef = $referenceNo !== '' ? " [Ref: {$referenceNo}]" : '';
        $extraNote = $notes !== '' ? " - {$notes}" : '';

        foreach ($openInvoices as $oi) {
            if ($remainingToApply <= 0.009) {
                break;
            }
            $invBal = round((float)$oi['balance_amount'], 2);
            if ($invBal <= 0) {
                continue;
            }
            $apply = round(min($invBal, $remainingToApply), 2);
            $newPaid = round((float)$oi['paid_amount'] + $apply, 2);
            $newBal = max(0.0, round((float)$oi['total_amount'] - $newPaid, 2));
            $newStatus = $newBal <= 0.009 ? 'Paid' : 'Partially Paid';

            $rcptNo = next_document_number('receipt');
            db_insert(
                "INSERT INTO payments (receipt_number, invoice_id, hospital_id, payment_date, payment_method, amount, payment_type, reference_no, notes, received_by, status)
                 VALUES (?, ?, ?, ?, ?, ?, 'Invoice Payment', ?, ?, ?, 'Completed')",
                [
                    $rcptNo,
                    (int)$oi['id'],
                    (int)$oi['hospital_id'],
                    $parsedDate,
                    $paymentMethod,
                    $apply,
                    $referenceNo ?: null,
                    "Khata Lump-Sum ({$target['name']} / {$oi['invoice_number']}){$batchRef}{$extraNote}",
                    $uid,
                ]
            );
            db_exec(
                "UPDATE invoices SET paid_amount = ?, balance_amount = ?, status = ? WHERE id = ?",
                [$newPaid, $newBal, $newStatus, (int)$oi['id']],
                'ddsi'
            );
            audit_log('KHATA_LUMPSUM_COLLECTED', 'finance', (int)$oi['id'], $oi['invoice_number'], null, [
                'party' => $target['name'],
                'applied' => $apply,
                'remaining_inv_bal' => $newBal,
                'method' => $paymentMethod,
                'receipt' => $rcptNo,
            ]);

            $receipts[] = $rcptNo;
            $settledCount++;
            $remainingToApply = round($remainingToApply - $apply, 2);
        }

        db_commit();
        return [
            'party_name' => $target['name'],
            'applied' => min($amount, $totalOpen),
            'receipts' => $receipts,
            'settled_invoices' => $settledCount,
            'remaining_due' => max(0.0, round($totalOpen - min($amount, $totalOpen), 2)),
        ];
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}

/**
 * Approve one or more Pending Stock ('Testing Pending') bags into Available Stock.
 */
function bbms_approve_pending_purchase_units(array $unitIds, int $uid): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $unitIds), fn($id) => $id > 0)));
    if (empty($ids)) {
        throw new RuntimeException('Please select at least one pending bag to approve.');
    }

    db_begin();
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $units = db_fetch_all(
            "SELECT * FROM blood_units WHERE id IN ({$ph}) AND is_deleted = 0 AND inventory_status = 'Testing Pending' FOR UPDATE",
            $ids
        );
        if (empty($units)) {
            throw new RuntimeException('No eligible Pending Stock bags found to approve.');
        }

        $mainLocId = bbms_get_main_available_location_id();
        $approvedCount = 0;

        foreach ($units as $u) {
            $unitId = (int)$u['id'];
            $bg = (string)($u['confirmed_blood_group'] ?: $u['initial_blood_group']);
            $methodKey = (stripos((string)($u['notes'] ?? ''), 'ELISA') !== false) ? 'elisa' : 'simple';

            $existingTests = (int)db_fetch_val("SELECT COUNT(*) FROM blood_unit_tests WHERE blood_unit_id = ?", [$unitId], 'i');
            if ($existingTests === 0) {
                bbms_apply_unit_screening_steps($unitId, (string)$u['barcode'], $bg, $methodKey, 'Non-Reactive', $uid);
            } else {
                $abo = preg_replace('/[+-]/', '', $bg);
                $rh = str_ends_with($bg, '-') ? 'Negative' : 'Positive';
                db_exec(
                    "UPDATE blood_units
                     SET confirmed_blood_group = ?, abo_group = ?, rh_factor = ?, group_status = 'Confirmed',
                         testing_status = 'Approved', processing_status = 'Not Applicable',
                         inventory_status = 'Available', storage_location_id = ?, is_quarantined = 0, quarantine_reason = NULL
                     WHERE id = ?",
                    [$bg, $abo, $rh, $mainLocId, $unitId]
                );
            }

            record_inventory_movement([
                'blood_unit_id' => $unitId,
                'from_status' => 'Testing Pending',
                'to_status' => 'Available',
                'from_location_id' => $u['storage_location_id'],
                'to_location_id' => $mainLocId,
                'transaction_type' => 'Testing',
                'reference_type' => 'pending_approval',
                'reference_id' => (int)$u['donation_id'],
                'reference_code' => (string)$u['unit_code'],
                'reason' => 'Approved from Pending Stock into Available Stock',
            ]);
            audit_log('PENDING_STOCK_APPROVED', 'inventory', $unitId, (string)$u['unit_code'], null, ['bg' => $bg]);
            $approvedCount++;
        }

        db_commit();
        return $approvedCount;
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}
