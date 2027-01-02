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
            'general',
            'blood_group_display_format',
            've',
            'string',
            'Blood Group Display Format',
            've (A +ve / A -ve), pos_neg (A Pos / A Neg), or symbol (A+ / A-)',
        ],
        [
            'general',
            'blood_bank_logo_path',
            '',
            'string',
            'Blood Bank Logo Path',
            'Relative path under APP_ROOT for uploaded blood bank/report logo',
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
            '',
            'string',
            'Report Center Title',
            'Main title printed at top of Reports (leave blank to use System Settings Blood Bank Name)',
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
            '',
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
            '',
            'string',
            'Right Signatory Name',
            'Consultant Pathologist name on report',
        ],
        [
            'reports',
            'report_signatory_right_title',
            'Consultant Pathologist',
            'string',
            'Right Signatory Title',
            'Qualification & title under right signatory',
        ],
        [
            'reports',
            'report_footer_address',
            '',
            'string',
            'Report Footer Address & Phones',
            'Optional override (leave blank to automatically use System Settings Address & Phone)',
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

    // Ensure 'Due' payment option exists in dynamic payment_method lookups and keep order: Cash, Due, Bank Transfer, Online, Cheque
    $dueRow = db_fetch_one("SELECT id, sort_order FROM dynamic_lookup_items WHERE lookup_group = 'payment_method' AND item_code = 'DUE'");
    if (!$dueRow) {
        db_exec(
            "INSERT IGNORE INTO dynamic_lookup_items (lookup_group, item_code, item_label, meta_json, sort_order, is_active, is_deleted)
             VALUES ('payment_method', 'DUE', 'Due', NULL, 2, 1, 0)"
        );
    }
    if (!$dueRow || (int)$dueRow['sort_order'] !== 2) {
        $orderMap = ['CASH' => 1, 'DUE' => 2, 'BANK' => 3, 'ONLINE' => 4, 'CHEQUE' => 5];
        foreach ($orderMap as $pCode => $pSort) {
            db_exec(
                "UPDATE dynamic_lookup_items SET sort_order = ? WHERE lookup_group = 'payment_method' AND item_code = ?",
                [$pSort, $pCode],
                'is'
            );
        }
    }

    // Switch legacy 'd M Y' to routine Pakistani DD/MM/YYYY ('d/m/Y') automatically
    $curDateFmt = (string)setting('date_format', 'd/m/Y');
    if ($curDateFmt === 'd M Y') {
        db_exec("UPDATE system_settings SET setting_value = 'd/m/Y' WHERE setting_key = 'date_format' AND setting_value = 'd M Y'");
        db_exec("UPDATE system_settings SET setting_value = 'd/m/Y h:i A' WHERE setting_key = 'datetime_format' AND setting_value = 'd M Y h:i A'");
        load_settings(true);
    }

    bbms_ensure_issue_share_columns();
    bbms_ensure_rbac_roles_and_staff();
}

function bbms_ensure_rbac_roles_and_staff(bool $forceSync = false): void
{
    static $done = false;
    if ($done && !$forceSync) {
        return;
    }
    $done = true;

    if (!$forceSync && (string)setting('bbms_rbac_roles_v1_synced', '') === '1') {
        return;
    }

    $allPermRows = db_fetch_all("SELECT id, permission_key FROM permissions");
    $permIdByKey = [];
    foreach ($allPermRows as $pr) {
        $permIdByKey[(string)$pr['permission_key']] = (int)$pr['id'];
    }
    if (empty($permIdByKey)) {
        return;
    }

    $adminExcluded = [
        'settings.view', 'settings.edit',
        'roles.view', 'roles.create', 'roles.edit',
        'backup.view', 'backup.create', 'backup.approve', 'backup.export',
    ];
    $adminPermKeys = array_values(array_diff(array_keys($permIdByKey), $adminExcluded));

    $bloodBankKeys = [
        'dashboard.view', 'dashboard.export',
        'requests.view', 'requests.create', 'requests.edit', 'requests.approve',
        'inventory.view', 'inventory.create', 'inventory.edit', 'inventory.approve', 'inventory.adjust_stock', 'inventory.export', 'inventory.print',
        'components.view', 'components.create', 'components.edit', 'components.print',
        'issues.view', 'issues.create', 'issues.issue', 'issues.approve', 'issues.print', 'issues.export',
        'returns.view', 'returns.create', 'returns.receive', 'returns.approve',
        'discards.view', 'discards.create', 'discards.print',
        'donations.view', 'donations.create', 'donations.edit', 'donations.print',
        'donor_screening.view', 'donor_screening.create',
        'donors.view', 'donors.create', 'donors.edit', 'donors.print',
        'emergency_finder.view', 'emergency_finder.create',
        'certificates.view', 'certificates.create', 'certificates.print',
        'patients.view', 'patients.create', 'patients.edit',
        'hospitals.view', 'hospitals.create', 'hospitals.edit',
        'crossmatch.view', 'crossmatch.create', 'crossmatch.approve', 'crossmatch.print',
        'reservations.view', 'reservations.create',
        'reports.view', 'reports.print', 'reports.export',
        'finance.create',
    ];

    $labOnlyKeys = [
        'dashboard.view',
        'laboratory.view', 'laboratory.create', 'laboratory.edit', 'laboratory.approve', 'laboratory.reject', 'laboratory.view_restricted',
    ];

    $dualKeys = array_values(array_unique(array_merge($bloodBankKeys, $labOnlyKeys)));

    $roleDefs = [
        'admin' => [
            'role_name' => 'Admin',
            'description' => 'All operational controls (Blood Bank, Lab, Users, Finance, Reports) — excludes System Settings, Role Matrix & Backups',
            'is_system' => 1,
            'perms' => $adminPermKeys,
        ],
        'dual_operator' => [
            'role_name' => 'Blood Bank + Lab Operator',
            'description' => 'Full Blood Bank operations + Requests, Stock In/Out, Separation, Shift Sheet AND Lab Sheet (e.g. Samar)',
            'is_system' => 0,
            'perms' => $dualKeys,
        ],
        'blood_bank_operator' => [
            'role_name' => 'Blood Bank Only',
            'description' => 'Blood Bank operations, Requests, Pending Stock, Report/Issue, Stock In/Out, FFP, Separation & Shift Sheet — No Lab (e.g. Fatima)',
            'is_system' => 0,
            'perms' => $bloodBankKeys,
        ],
        'lab_operator' => [
            'role_name' => 'Lab Only',
            'description' => 'Lab Register Sheet & Screening access only — No Blood Bank stock or billing (e.g. Sneha)',
            'is_system' => 0,
            'perms' => $labOnlyKeys,
        ],
    ];

    $roleIdsByKey = [];
    foreach ($roleDefs as $rKey => $def) {
        $existingRole = db_fetch_one("SELECT id FROM roles WHERE role_key = ? LIMIT 1", [$rKey], 's');
        if ($existingRole) {
            $rid = (int)$existingRole['id'];
            db_exec(
                "UPDATE roles SET role_name = ?, description = ?, is_active = 1 WHERE id = ?",
                [$def['role_name'], $def['description'], $rid],
                'ssi'
            );
        } else {
            $rid = db_insert(
                "INSERT INTO roles (role_key, role_name, description, is_system, is_active) VALUES (?, ?, ?, ?, 1)",
                [$rKey, $def['role_name'], $def['description'], $def['is_system']]
            );
        }
        $roleIdsByKey[$rKey] = $rid;

        db_exec("DELETE FROM role_permissions WHERE role_id = ?", [$rid], 'i');
        foreach ($def['perms'] as $pKey) {
            $pid = $permIdByKey[$pKey] ?? 0;
            if ($pid > 0) {
                db_exec(
                    "INSERT IGNORE INTO role_permissions (role_id, permission_id, record_scope) VALUES (?, ?, 'all')",
                    [$rid, $pid],
                    'ii'
                );
            }
        }
    }

    $staffSpecs = [
        [
            'aliases' => ['samar', 'sammar', 'samar_khan'],
            'username' => 'samar',
            'full_name' => 'Samar',
            'designation' => 'Blood Bank & Lab Operator',
            'department' => 'Blood Bank & Laboratory',
            'role_key' => 'dual_operator',
        ],
        [
            'aliases' => ['sneha', 'saniha', 'snaha', 'sania'],
            'username' => 'sneha',
            'full_name' => 'Sneha',
            'designation' => 'Lab Operator',
            'department' => 'Laboratory',
            'role_key' => 'lab_operator',
        ],
        [
            'aliases' => ['fatima', 'fatma'],
            'username' => 'fatima',
            'full_name' => 'Fatima',
            'designation' => 'Blood Bank Operator',
            'department' => 'Blood Bank',
            'role_key' => 'blood_bank_operator',
        ],
    ];

    $defaultPassHash = password_hash('12345678', PASSWORD_DEFAULT);
    foreach ($staffSpecs as $sp) {
        $targetRoleId = (int)($roleIdsByKey[$sp['role_key']] ?? 0);
        if ($targetRoleId <= 0) {
            continue;
        }

        $placeholders = implode(',', array_fill(0, count($sp['aliases']), '?'));
        $userRow = db_fetch_one(
            "SELECT * FROM users WHERE LOWER(TRIM(username)) IN ({$placeholders}) ORDER BY is_deleted ASC, id ASC LIMIT 1",
            $sp['aliases']
        );
        if (!$userRow) {
            foreach ($sp['aliases'] as $al) {
                $userRow = db_fetch_one(
                    "SELECT * FROM users WHERE LOWER(TRIM(full_name)) LIKE ? ORDER BY is_deleted ASC, id ASC LIMIT 1",
                    [$al . '%']
                );
                if ($userRow) {
                    break;
                }
            }
        }

        if ($userRow) {
            $uId = (int)$userRow['id'];
            $passSql = (!empty($userRow['password_hash'])) ? (string)$userRow['password_hash'] : $defaultPassHash;
            db_exec(
                "UPDATE users
                 SET status = 'active', is_deleted = 0, deleted_at = NULL, deleted_by = NULL,
                     failed_login_attempts = 0, locked_until = NULL,
                     designation = IF(COALESCE(designation, '') = '', ?, designation),
                     department = IF(COALESCE(department, '') = '', ?, department),
                     password_hash = ?
                 WHERE id = ?",
                [$sp['designation'], $sp['department'], $passSql, $uId],
                'sssi'
            );
        } else {
            $uId = db_insert(
                "INSERT INTO users (username, full_name, designation, department, password_hash, status)
                 VALUES (?, ?, ?, ?, ?, 'active')",
                [$sp['username'], $sp['full_name'], $sp['designation'], $sp['department'], $defaultPassHash]
            );
        }

        db_exec("DELETE FROM user_roles WHERE user_id = ?", [$uId], 'i');
        db_insert("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)", [$uId, $targetRoleId], 'ii');
    }

    $syncExists = db_fetch_val("SELECT id FROM system_settings WHERE setting_key = 'bbms_rbac_roles_v1_synced'");
    if ($syncExists) {
        db_exec("UPDATE system_settings SET setting_value = '1' WHERE setting_key = 'bbms_rbac_roles_v1_synced'");
    } else {
        db_exec(
            "INSERT IGNORE INTO system_settings (setting_group, setting_key, setting_value, value_type, label, description)
             VALUES ('security', 'bbms_rbac_roles_v1_synced', '1', 'string', 'RBAC Staff Hierarchy Synced', 'Auto-configured Super Admin, Admin, Blood Bank + Lab, Blood Bank Only, and Lab Only roles and staff accounts')"
        );
    }
    load_settings(true);
}

function bbms_ensure_issue_share_columns(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $cols = [
        'ref_by' => "ALTER TABLE `blood_issues` ADD COLUMN `ref_by` VARCHAR(120) NOT NULL DEFAULT '' AFTER `notes`",
        'share_amount' => "ALTER TABLE `blood_issues` ADD COLUMN `share_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `ref_by`",
        'share_paid' => "ALTER TABLE `blood_issues` ADD COLUMN `share_paid` TINYINT(1) NOT NULL DEFAULT 0 AFTER `share_amount`",
        'share_paid_at' => "ALTER TABLE `blood_issues` ADD COLUMN `share_paid_at` DATETIME NULL DEFAULT NULL AFTER `share_paid`",
        'share_paid_by' => "ALTER TABLE `blood_issues` ADD COLUMN `share_paid_by` INT(10) UNSIGNED NULL DEFAULT NULL AFTER `share_paid_at`",
        'share_expense_id' => "ALTER TABLE `blood_issues` ADD COLUMN `share_expense_id` INT(10) UNSIGNED NULL DEFAULT NULL AFTER `share_paid_by`",
    ];
    foreach ($cols as $colName => $alterSql) {
        $exists = db_fetch_val(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'blood_issues' AND COLUMN_NAME = ?",
            [$colName],
            's'
        );
        if ((int)$exists === 0) {
            try {
                db()->query($alterSql);
            } catch (Throwable $e) {
                error_log('[BBMS Issue Share Column] ' . $e->getMessage());
            }
        }
    }
}

function bbms_mark_issue_share_paid(int $issueId, int $uid): array
{
    bbms_ensure_issue_share_columns();
    if ($issueId <= 0) {
        throw new RuntimeException('Invalid Issue ID.');
    }
    db_begin();
    try {
        $iss = db_fetch_one(
            "SELECT bi.*, p.full_name AS patient_name
             FROM blood_issues bi
             LEFT JOIN patients p ON p.id = bi.patient_id
             WHERE bi.id = ? FOR UPDATE",
            [$issueId],
            'i'
        );
        if (!$iss || ($iss['status'] ?? '') === 'Voided') {
            throw new RuntimeException('Issue record not found or cancelled.');
        }
        $shareAmt = round((float)($iss['share_amount'] ?? 0), 2);
        if ($shareAmt <= 0.009) {
            throw new RuntimeException('No Referral / Doctor Share amount set on this issue.');
        }
        if (!empty($iss['share_paid'])) {
            throw new RuntimeException('Share has already been marked Paid for ' . $iss['issue_code'] . '.');
        }

        $refBy = trim((string)($iss['ref_by'] ?? ''));
        $patName = trim((string)($iss['patient_name'] ?? 'Patient'));
        $expCode = next_document_number('expense');
        $expDesc = "Issue Share Paid ({$iss['issue_code']}) — {$patName}" . ($refBy !== '' ? " | Ref: {$refBy}" : '');
        $expId = db_insert(
            "INSERT INTO expenses (expense_code, expense_date, category, amount, payment_method, vendor_name, reference_no, description, created_by, approved_by, approved_at, status)
             VALUES (?, CURDATE(), 'Referral / Dr Share', ?, 'Cash', ?, ?, ?, ?, ?, NOW(), 'Approved')",
            [$expCode, $shareAmt, ($refBy !== '' ? $refBy : 'Referral Share'), (string)$iss['issue_code'], $expDesc, $uid, $uid]
        );

        db_exec(
            "UPDATE blood_issues
             SET share_paid = 1, share_paid_at = NOW(), share_paid_by = ?, share_expense_id = ?
             WHERE id = ?",
            [$uid, $expId, $issueId],
            'iii'
        );

        audit_log('ISSUE_SHARE_PAID', 'blood_issues', $issueId, (string)$iss['issue_code'], null, [
            'ref_by' => $refBy,
            'share_amount' => $shareAmt,
            'expense_code' => $expCode,
        ]);
        db_commit();
        return [
            'issue_id' => $issueId,
            'issue_code' => (string)$iss['issue_code'],
            'ref_by' => $refBy,
            'share_amount' => $shareAmt,
            'expense_id' => $expId,
            'expense_code' => $expCode,
        ];
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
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

/**
 * Quick-register (or update phone of) a Hospital / Regular Party with only Name & Phone.
 */
function bbms_create_or_update_quick_hospital(string $name, string $phone, int $uid): array
{
    $name = trim(preg_replace('/\s+/', ' ', $name));
    $phone = trim($phone);
    if ($name === '') {
        throw new RuntimeException('Please enter Hospital / Party Name.');
    }

    $existing = db_fetch_one(
        "SELECT * FROM hospitals WHERE is_deleted = 0 AND LOWER(TRIM(hospital_name)) = LOWER(?) LIMIT 1",
        [$name]
    );
    if ($existing) {
        if ((string)($existing['status'] ?? '') !== 'Active' || !empty($existing['hide_from_khata'])) {
            db_exec("UPDATE hospitals SET status = 'Active', hide_from_khata = 0 WHERE id = ?", [(int)$existing['id']], 'i');
        }
        $curPhone = trim((string)($existing['contact_phone'] ?? ''));
        if ($phone !== '' && ($curPhone === '' || $curPhone === '—' || $curPhone === '0000-0000000')) {
            db_exec("UPDATE hospitals SET contact_phone = ? WHERE id = ?", [$phone, (int)$existing['id']], 'si');
            $existing['contact_phone'] = $phone;
        }
        $hiddenList = bbms_get_hidden_khata_parties();
        $nkName = strtolower(trim(preg_replace('/\s+/', ' ', $name)));
        if (in_array($nkName, $hiddenList, true)) {
            bbms_set_hidden_khata_parties(array_values(array_diff($hiddenList, [$nkName])));
        }
        $existing['_created'] = false;
        return $existing;
    }

    $code = next_document_number('hospital');
    $savePhone = ($phone !== '') ? $phone : '—';
    $hid = db_insert(
        "INSERT INTO hospitals (hospital_code, hospital_name, hospital_type, address, city, contact_person, contact_phone, status, notes, created_by)
         VALUES (?, ?, 'Hospital / Regular Party', 'Registered Party', 'Local', ?, ?, 'Active', 'Added via Quick Party / Khata Registration', ?)",
        [$code, $name, $name, $savePhone, $uid]
    );
    audit_log('HOSPITAL_CREATED', 'hospitals', $hid, $code, null, ['name' => $name, 'phone' => $savePhone]);

    $row = db_fetch_one("SELECT * FROM hospitals WHERE id = ?", [$hid], 'i');
    $row['_created'] = true;
    return $row;
}

/**
 * Resolve or create a backing patient anchor row for direct Hospital-level dispatches (FK requirement).
 */
function bbms_get_or_create_hospital_account_patient(int $hospitalId, string $fallbackBg, int $uid): int
{
    $existing = db_fetch_one(
        "SELECT id FROM patients WHERE is_deleted = 0 AND hospital_id = ? AND diagnosis = 'Hospital Account' ORDER BY id ASC LIMIT 1",
        [$hospitalId],
        'i'
    );
    if ($existing) {
        return (int)$existing['id'];
    }

    $hosp = db_fetch_one("SELECT * FROM hospitals WHERE id = ? AND is_deleted = 0", [$hospitalId], 'i');
    if (!$hosp) {
        throw new RuntimeException('Selected Hospital / Regular Party was not found.');
    }
    $patCode = next_document_number('patient');
    $phone = trim((string)($hosp['contact_phone'] ?? ''));
    if ($phone === '—' || $phone === '0000-0000000') {
        $phone = '';
    }
    $patId = db_insert(
        "INSERT INTO patients (patient_code, full_name, gender, age_years, hospital_id, consultant_name, blood_group, diagnosis, contact_phone, status, created_by)
         VALUES (?, ?, 'Other', 0, ?, 'Hospital Order', ?, 'Hospital Account', ?, 'Active', ?)",
        [$patCode, (string)$hosp['hospital_name'], $hospitalId, $fallbackBg, $phone, $uid]
    );
    audit_log('PATIENT_CREATED', 'patients', $patId, $patCode, null, ['hospital_id' => $hospitalId, 'type' => 'Hospital Account']);
    return $patId;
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
    $isFfp = (strcasecmp(trim($bloodGroup), 'FFP') === 0);
    $abo = $isFfp ? 'FFP' : preg_replace('/[+-]/', '', $bloodGroup);
    $rh = $isFfp ? 'Plasma' : (str_ends_with($bloodGroup, '-') ? 'Negative' : 'Positive');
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
 * Ensure hospitals.hide_from_khata exists (zero manual migration) for safe zero-balance Party Khata removal.
 */
function bbms_ensure_khata_hide_support(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        if (!db_fetch_one("SHOW COLUMNS FROM `hospitals` LIKE 'hide_from_khata'")) {
            db_exec("ALTER TABLE `hospitals` ADD COLUMN `hide_from_khata` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`");
        }
    } catch (Throwable $e) {
    }
}

function bbms_get_hidden_khata_parties(): array
{
    $raw = setting('hidden_khata_parties', []);
    $arr = is_array($raw) ? $raw : json_decode((string)$raw, true);
    if (!is_array($arr)) {
        return [];
    }
    return array_values(array_unique(array_filter(array_map(
        fn($s) => strtolower(trim(preg_replace('/\s+/', ' ', (string)$s))),
        $arr
    ), fn($s) => $s !== '')));
}

function bbms_set_hidden_khata_parties(array $names): void
{
    $clean = array_values(array_unique(array_filter(array_map(
        fn($s) => strtolower(trim(preg_replace('/\s+/', ' ', (string)$s))),
        $names
    ), fn($s) => $s !== '')));
    $json = json_encode($clean, JSON_UNESCAPED_UNICODE);
    $exists = db_fetch_val("SELECT id FROM system_settings WHERE setting_key = 'hidden_khata_parties' LIMIT 1");
    if ($exists) {
        db_exec("UPDATE system_settings SET setting_value = ?, value_type = 'json', is_deleted = 0 WHERE setting_key = 'hidden_khata_parties'", [$json], 's');
    } else {
        db_exec(
            "INSERT INTO system_settings (setting_group, setting_key, setting_value, value_type, label, description)
             VALUES ('general', 'hidden_khata_parties', ?, 'json', 'Hidden Khata Parties', 'Zero-balance parties removed from Party Khata list')",
            [$json]
        );
    }
    load_settings(true);
}

/**
 * Safely delete/remove a zero-balance Party Khata without breaking historical bills, patient khatas, or shift cash totals.
 */
function bbms_delete_zero_balance_party_khata(string $partyName, int $hospitalId, int $uid): string
{
    bbms_ensure_khata_hide_support();
    $clean = trim(preg_replace('/\s+/', ' ', $partyName));
    if ($clean === '') {
        throw new RuntimeException('Invalid party name.');
    }
    $normTarget = strtolower($clean);
    $matched = null;
    foreach (bbms_get_unified_party_directory(true) as $up) {
        if ($up['norm_key'] === $normTarget || strcasecmp($up['name'], $clean) === 0) {
            $matched = $up;
            break;
        }
    }
    if (!$matched) {
        throw new RuntimeException("Party '{$clean}' was not found in active Party Khata.");
    }
    if ((float)$matched['receivable_due'] > 0.009 || (float)$matched['payable_due'] > 0.009) {
        throw new RuntimeException(
            "Safety Block: Cannot delete '{$matched['name']}' while Receivable (" . format_money($matched['receivable_due']) . ") or Payable (" . format_money($matched['payable_due']) . ") balance is still open. Collect or settle to PKR 0.00 first."
        );
    }

    $hid = $hospitalId > 0 ? $hospitalId : (int)($matched['hospital_id'] ?? 0);
    if ($hid > 0) {
        $refCnt = (int)db_fetch_val("SELECT COUNT(*) FROM invoices WHERE hospital_id = ? AND is_deleted = 0", [$hid], 'i')
            + (int)db_fetch_val("SELECT COUNT(*) FROM blood_issues WHERE hospital_id = ?", [$hid], 'i')
            + (int)db_fetch_val("SELECT COUNT(*) FROM blood_requests WHERE hospital_id = ? AND is_deleted = 0", [$hid], 'i')
            + (int)db_fetch_val("SELECT COUNT(*) FROM patients WHERE hospital_id = ? AND is_deleted = 0 AND COALESCE(diagnosis,'') != 'Hospital Account'", [$hid], 'i');
        if ($refCnt === 0) {
            db_exec("UPDATE hospitals SET is_deleted = 1, status = 'Inactive', hide_from_khata = 1 WHERE id = ?", [$hid], 'i');
        } else {
            // Keep is_deleted=0 so settled historical invoices & patient records remain intact, while removing from Party Khata & dropdowns
            db_exec("UPDATE hospitals SET status = 'Inactive', hide_from_khata = 1 WHERE id = ?", [$hid], 'i');
        }
    }

    $hidden = bbms_get_hidden_khata_parties();
    if (!in_array($normTarget, $hidden, true)) {
        $hidden[] = $normTarget;
        bbms_set_hidden_khata_parties($hidden);
    }

    audit_log('PARTY_KHATA_DELETED', 'finance', $hid > 0 ? $hid : null, $matched['name'], ['receivable_due' => 0, 'payable_due' => 0], ['removed_from_khata' => true], 'Zero-balance Party Khata removed');
    return (string)$matched['name'];
}

/**
 * Fetch all active sales invoices with patient, hospital, and bag summaries (ONLY_FULL_GROUP_BY safe).
 */
function bbms_fetch_all_sales_invoices(): array
{
    bbms_ensure_khata_hide_support();
    return db_fetch_all(
        "SELECT inv.id AS invoice_id, inv.invoice_number, inv.invoice_date, inv.hospital_id, inv.patient_id,
                inv.issue_id, inv.subtotal, inv.discount_amount, inv.total_amount, inv.paid_amount, inv.balance_amount,
                inv.status, inv.notes,
                h.hospital_code, h.hospital_name, COALESCE(h.hide_from_khata, 0) AS hospital_khata_hidden,
                p.patient_code, p.full_name AS patient_name, p.contact_phone, p.blood_group AS patient_bg,
                COALESCE(p.diagnosis, '') AS patient_diagnosis,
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
 * Group receivable sales invoices into Khatas ('patient', 'buyer', or 'hospital').
 */
function bbms_get_receivable_khatas(string $mode = 'buyer', bool $onlyWithDue = false): array
{
    $rows = bbms_fetch_all_sales_invoices();
    $groups = [];
    $pidToGroupKey = [];
    foreach ($rows as $r) {
        $hospId = (int)$r['hospital_id'];
        $patId = (int)($r['patient_id'] ?? 0);
        if ($mode === 'patient' && ($patId <= 0 || ($r['patient_diagnosis'] ?? '') === 'Hospital Account')) {
            continue;
        }
        if ($mode === 'hospital') {
            if (!empty($r['hospital_khata_hidden']) && (float)$r['balance_amount'] <= 0.009) {
                continue;
            }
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
                'blood_group' => (string)($r['patient_bg'] ?? ''),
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
        if ($patId > 0) {
            if (!in_array($patId, $g['patient_ids'], true)) {
                $g['patient_ids'][] = $patId;
            }
            $pidToGroupKey[$patId] = $key;
        }
        if (($g['blood_group'] ?? '') === '' && !empty($r['patient_bg'])) {
            $g['blood_group'] = (string)$r['patient_bg'];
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

    if ($mode === 'hospital' && !$onlyWithDue) {
        $allHosp = db_fetch_all(
            "SELECT id, hospital_code, hospital_name, contact_phone
             FROM hospitals
             WHERE is_deleted = 0 AND status = 'Active' AND COALESCE(hide_from_khata, 0) = 0 AND hospital_name != 'Walk-In / Direct Counter'
             ORDER BY hospital_name ASC"
        );
        foreach ($allHosp as $hp) {
            $hk = (string)$hp['id'];
            if (!isset($groups[$hk])) {
                $groups[$hk] = [
                    'key' => $hk,
                    'mode' => 'hospital',
                    'name' => (string)$hp['hospital_name'],
                    'sub_label' => (string)$hp['hospital_code'],
                    'phone' => trim((string)($hp['contact_phone'] === '—' || $hp['contact_phone'] === '0000-0000000' ? '' : $hp['contact_phone'])),
                    'hospital_id' => (int)$hp['id'],
                    'hospital_name' => (string)$hp['hospital_name'],
                    'blood_group' => '',
                    'codes' => [(string)$hp['hospital_code']],
                    'patient_ids' => [],
                    'bill_count' => 0,
                    'due_bill_count' => 0,
                    'total_amount' => 0.0,
                    'paid_amount' => 0.0,
                    'balance_amount' => 0.0,
                    'last_date' => '',
                    'invoices' => [],
                ];
            }
        }
    } elseif (in_array($mode, ['patient', 'buyer'], true) && !$onlyWithDue) {
        $allPatients = db_fetch_all(
            "SELECT p.id, p.patient_code, p.full_name, p.contact_phone, p.blood_group, p.hospital_id,
                    COALESCE(h.hospital_name, '') AS hospital_name
             FROM patients p
             LEFT JOIN hospitals h ON h.id = p.hospital_id
             WHERE p.is_deleted = 0 AND COALESCE(p.diagnosis, '') != 'Hospital Account'
             ORDER BY p.id DESC"
        );
        foreach ($allPatients as $pt) {
            $ptId = (int)$pt['id'];
            $ptHospId = (int)($pt['hospital_id'] ?? 0);
            $ptCode = (string)($pt['patient_code'] ?? '');
            $existingKey = $pidToGroupKey[$ptId] ?? bbms_party_key_from_row((string)$pt['full_name'], $pt['contact_phone'] ?? '', $ptHospId);
            if (isset($groups[$existingKey])) {
                if ($ptCode !== '' && !in_array($ptCode, $groups[$existingKey]['codes'], true)) {
                    $groups[$existingKey]['codes'][] = $ptCode;
                }
                if (!in_array($ptId, $groups[$existingKey]['patient_ids'], true)) {
                    $groups[$existingKey]['patient_ids'][] = $ptId;
                }
                if (($groups[$existingKey]['blood_group'] ?? '') === '' && !empty($pt['blood_group'])) {
                    $groups[$existingKey]['blood_group'] = (string)$pt['blood_group'];
                }
            } else {
                $groups[$existingKey] = [
                    'key' => $existingKey,
                    'mode' => $mode,
                    'name' => (string)$pt['full_name'],
                    'sub_label' => (string)($pt['hospital_name'] ?: 'Walk-In / Direct Counter'),
                    'phone' => trim((string)($pt['contact_phone'] ?? '')),
                    'hospital_id' => $ptHospId,
                    'hospital_name' => (string)$pt['hospital_name'],
                    'blood_group' => (string)($pt['blood_group'] ?? ''),
                    'codes' => $ptCode !== '' ? [$ptCode] : [],
                    'patient_ids' => [$ptId],
                    'bill_count' => 0,
                    'due_bill_count' => 0,
                    'total_amount' => 0.0,
                    'paid_amount' => 0.0,
                    'balance_amount' => 0.0,
                    'last_date' => '',
                    'invoices' => [],
                ];
            }
        }
    }

    // Attach Pure Ledger Receipt Vouchers (fixed bills + separate receipt vouchers)
    $recVouchers = bbms_fetch_active_ledger_vouchers('receivable');
    $vByKey = [];
    $vByHospExact = [];
    foreach ($recVouchers as $rv) {
        $rvScope = (string)($rv['party_scope'] ?? '');
        if ($mode === 'hospital') {
            if ($rvScope !== 'hospital') {
                continue;
            }
            $vk = ((int)($rv['hospital_id'] ?? 0) > 0)
                ? (string)(int)$rv['hospital_id']
                : trim((string)$rv['party_key']);
            $vByKey[$vk][] = $rv;
        } else {
            if (in_array($rvScope, ['patient', 'buyer'], true)) {
                $vk = trim((string)$rv['party_key']);
                $vByKey[$vk][] = $rv;
            } elseif ($mode === 'buyer' && $rvScope === 'hospital' && (int)($rv['hospital_id'] ?? 0) > 0) {
                $hkMatch = (int)$rv['hospital_id'] . '|' . strtolower(trim(preg_replace('/\s+/', ' ', (string)$rv['party_name'])));
                $vByHospExact[$hkMatch][] = $rv;
            }
        }
    }
    foreach ($groups as &$g) {
        $matched = $vByKey[(string)$g['key']] ?? [];
        if ($mode === 'buyer' && (int)($g['hospital_id'] ?? 0) > 0) {
            $gHospNameMatch = (int)$g['hospital_id'] . '|' . strtolower(trim(preg_replace('/\s+/', ' ', (string)$g['name'])));
            if (!empty($vByHospExact[$gHospNameMatch])) {
                $matched = array_merge($matched, $vByHospExact[$gHospNameMatch]);
            }
        }
        $vSum = 0.0;
        foreach ($matched as $mv) {
            $vSum += (float)$mv['amount'];
            if (!empty($mv['voucher_date']) && (string)$mv['voucher_date'] > (string)$g['last_date']) {
                $g['last_date'] = (string)$mv['voucher_date'];
            }
        }
        $vSum = round($vSum, 2);
        $g['vouchers'] = $matched;
        $g['voucher_paid_amount'] = $vSum;
        if ($vSum > 0) {
            $g['paid_amount'] = round((float)$g['paid_amount'] + $vSum, 2);
            $g['balance_amount'] = max(0.0, round((float)$g['balance_amount'] - $vSum, 2));
            if ($g['balance_amount'] <= 0.009) {
                $g['due_bill_count'] = 0;
            } else {
                // Allocate receipt vouchers FIFO across due invoices so due_bill_count reflects remaining open bills
                $invsAsc = $g['invoices'];
                usort($invsAsc, static function (array $a, array $b): int {
                    return strcmp((string)$a['invoice_date'], (string)$b['invoice_date'])
                        ?: ((int)$a['invoice_id'] <=> (int)$b['invoice_id']);
                });
                $remCredit = $vSum;
                $openCount = 0;
                foreach ($invsAsc as $invRow) {
                    if (!in_array($invRow['status'], ['Unpaid', 'Partially Paid'], true)) {
                        continue;
                    }
                    $invBal = round((float)$invRow['balance_amount'], 2);
                    if ($invBal <= 0.009) {
                        continue;
                    }
                    if ($remCredit >= $invBal - 0.009) {
                        $remCredit = max(0.0, round($remCredit - $invBal, 2));
                    } else {
                        $remCredit = 0.0;
                        $openCount++;
                    }
                }
                $g['due_bill_count'] = $openCount;
            }
        }
    }
    unset($g);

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
 * Record a separate Receivable Receipt Voucher (RV-...) without mutating/editing old invoices.
 * Keeps original bills 100% fixed as historical records.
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

    $totalOpen = round((float)$target['balance_amount'], 2);
    if ($totalOpen <= 0.009) {
        throw new RuntimeException('No due balance remaining for ' . $target['name'] . '.');
    }
    if ($amount > $totalOpen + 0.01) {
        throw new RuntimeException('Payment (' . format_money($amount) . ') cannot exceed total remaining Khata balance (' . format_money($totalOpen) . ').');
    }

    $applied = round(min($amount, $totalOpen), 2);
    $hospId = ($mode === 'hospital') ? (int)($target['hospital_id'] ?? 0) : ((int)($target['hospital_id'] ?? 0) ?: null);

    $voucher = bbms_record_ledger_voucher(
        'receivable',
        $mode,
        (string)$target['key'],
        (string)$target['name'],
        $hospId,
        $applied,
        $paymentMethod,
        $parsedDate,
        $referenceNo,
        $notes,
        $uid
    );

    return [
        'party_name' => $target['name'],
        'applied' => $applied,
        'voucher_code' => (string)$voucher['voucher_code'],
        'receipts' => [(string)$voucher['voucher_code']],
        'settled_invoices' => 0,
        'remaining_due' => max(0.0, round($totalOpen - $applied, 2)),
    ];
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
                $isFfp = (strcasecmp(trim($bg), 'FFP') === 0);
                $abo = $isFfp ? 'FFP' : preg_replace('/[+-]/', '', $bg);
                $rh = $isFfp ? 'Plasma' : (str_ends_with($bg, '-') ? 'Negative' : 'Positive');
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


/**
 * Count Pending Stock ('Testing Pending') blood bags awaiting verification/approval.
 */
function bbms_get_pending_stock_count(): int
{
    return (int)db_fetch_val(
        "SELECT COUNT(*) FROM blood_units WHERE is_deleted = 0 AND inventory_status = 'Testing Pending'"
    );
}

/**
 * Fetch Pending Stock ('Testing Pending') blood bags with optional blood group filter.
 */
function bbms_get_pending_stock_units(?string $bloodGroup = null): array
{
    $where = "bu.is_deleted = 0 AND bu.inventory_status = 'Testing Pending'";
    $params = [];
    if ($bloodGroup !== null && $bloodGroup !== '') {
        $where .= " AND COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) = ?";
        $params[] = $bloodGroup;
    }
    return db_fetch_all(
        "SELECT bu.id, bu.unit_code, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group,
                bu.expiry_date, bu.collection_datetime, bu.created_at, bu.donation_id, bu.volume_ml, bu.notes,
                d.full_name AS supplier_name, d.donor_type,
                bc.short_code AS comp_code, bc.name AS comp_name,
                COALESCE(don.donation_code, '') AS donation_code,
                COALESCE(u.full_name, 'Staff') AS entered_by
         FROM blood_units bu
         INNER JOIN donors d ON d.id = bu.donor_id
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         LEFT JOIN donations don ON don.id = bu.donation_id
         LEFT JOIN users u ON u.id = bu.collection_staff_id
         WHERE {$where}
         ORDER BY COALESCE(bu.created_at, bu.collection_datetime) DESC, bu.id DESC",
        $params
    );
}

/**
 * Reject / discard one or more Pending Stock ('Testing Pending') bags.
 */
function bbms_discard_pending_purchase_units(array $unitIds, int $uid): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $unitIds), fn($id) => $id > 0)));
    if (empty($ids)) {
        throw new RuntimeException('Please select at least one pending bag to discard.');
    }

    db_begin();
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $units = db_fetch_all(
            "SELECT * FROM blood_units WHERE id IN ({$ph}) AND is_deleted = 0 AND inventory_status = 'Testing Pending' FOR UPDATE",
            $ids
        );
        if (empty($units)) {
            throw new RuntimeException('No eligible Pending Stock bags found to discard.');
        }

        $discardedCount = 0;
        foreach ($units as $u) {
            $unitId = (int)$u['id'];
            db_exec(
                "UPDATE blood_units
                 SET inventory_status = 'Discarded', testing_status = 'Rejected',
                     is_quarantined = 0, quarantine_reason = 'Rejected during Pending Stock verification'
                 WHERE id = ?",
                [$unitId],
                'i'
            );
            record_inventory_movement([
                'blood_unit_id' => $unitId,
                'from_status' => 'Testing Pending',
                'to_status' => 'Discarded',
                'from_location_id' => $u['storage_location_id'],
                'to_location_id' => null,
                'transaction_type' => 'Discard',
                'reference_type' => 'pending_rejection',
                'reference_id' => (int)$u['donation_id'],
                'reference_code' => (string)$u['unit_code'],
                'reason' => 'Rejected / discarded from Pending Stock',
            ]);
            audit_log('PENDING_STOCK_DISCARDED', 'inventory', $unitId, (string)$u['unit_code']);
            $discardedCount++;
        }

        db_commit();
        return $discardedCount;
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}

/**
 * Directly discard one or more non-issued inventory bags without any billing,
 * party khata, or payment side effects.
 */
function bbms_discard_inventory_units(array $unitIds, string $reasonCat, string $reasonDetails, int $uid): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $unitIds), fn($id) => $id > 0)));
    if (empty($ids)) {
        throw new RuntimeException('Please select at least one bag to discard.');
    }

    $allowedReasons = [
        'Expired', 'Failed screening', 'Contaminated', 'Damaged bag',
        'Temperature excursion', 'Collection failure', 'Processing failure',
        'Incompatible / unsuitable status', 'Quality control failure', 'Other',
    ];
    $reasonCat = in_array($reasonCat, $allowedReasons, true) ? $reasonCat : 'Other';
    $reasonDet = trim($reasonDetails) !== '' ? trim($reasonDetails) : $reasonCat;

    db_begin();
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $units = db_fetch_all(
            "SELECT * FROM blood_units
             WHERE id IN ({$ph})
               AND is_deleted = 0
               AND inventory_status NOT IN ('Issued', 'Discarded', 'Transferred')
             FOR UPDATE",
            $ids
        );
        if (empty($units)) {
            throw new RuntimeException('No eligible active bags found to discard.');
        }

        $discardedCount = 0;
        foreach ($units as $unit) {
            $unitId = (int)$unit['id'];
            $dscCode = next_document_number('discard');
            $dscId = db_insert(
                "INSERT INTO blood_discards (discard_code, blood_unit_id, component_id, blood_group, quantity, reason_category, reason_details, discard_datetime, initiated_by, approved_by, approved_at, witness_name, status)
                 VALUES (?, ?, ?, ?, 1, ?, ?, NOW(), ?, ?, NOW(), '', 'Approved')",
                [
                    $dscCode,
                    $unitId,
                    (int)$unit['component_id'],
                    ($unit['confirmed_blood_group'] ?: $unit['initial_blood_group']),
                    $reasonCat,
                    $reasonDet,
                    $uid,
                    $uid,
                ]
            );

            db_exec(
                "UPDATE blood_units
                 SET inventory_status = 'Discarded', is_reserved = 0, reserved_for_request_id = NULL,
                     is_quarantined = 1, quarantine_reason = ?
                 WHERE id = ?",
                ["Discard ({$dscCode}): {$reasonCat}", $unitId],
                'si'
            );

            record_inventory_movement([
                'blood_unit_id' => $unitId,
                'from_status' => $unit['inventory_status'],
                'to_status' => 'Discarded',
                'from_location_id' => $unit['storage_location_id'],
                'to_location_id' => $unit['storage_location_id'],
                'transaction_type' => 'Discard',
                'approved_by' => $uid,
                'reference_type' => 'blood_discard',
                'reference_id' => $dscId,
                'reference_code' => $dscCode,
                'reason' => "{$reasonCat}: {$reasonDet}",
            ]);

            audit_log(
                'BLOOD_DISCARD_APPROVED',
                'discards',
                $dscId,
                $dscCode,
                ['unit' => $unit['barcode'], 'from_status' => $unit['inventory_status']],
                ['status' => 'Discarded', 'reason' => $reasonCat],
                $reasonDet
            );
            $discardedCount++;
        }

        db_commit();
        return $discardedCount;
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}

/**
 * Fetch Pending Stock lifecycle history (bags entered as Pending Stock,
 * including Still Pending, Approved -> Available Stock, and Rejected -> Discarded),
 * filterable by date range, blood group, supplier/bag/staff query, and outcome.
 */
function bbms_get_pending_stock_history(array $filters = []): array
{
    $fromDate = trim((string)($filters['from_date'] ?? ''));
    $toDate = trim((string)($filters['to_date'] ?? ''));
    $bgFilter = trim((string)($filters['blood_group'] ?? ''));
    $outcome = trim((string)($filters['outcome'] ?? ''));
    $q = trim((string)($filters['q'] ?? ''));
    $limit = max(1, min(500, (int)($filters['limit'] ?? 150)));

    $where = [
        "bu.is_deleted = 0",
        "(bu.inventory_status = 'Testing Pending' OR im_enter.id IS NOT NULL OR im_res.id IS NOT NULL)",
    ];
    $params = [];

    if ($fromDate !== '') {
        $where[] = "DATE(COALESCE(im_enter.transaction_at, bu.created_at)) >= ?";
        $params[] = $fromDate;
    }
    if ($toDate !== '') {
        $where[] = "DATE(COALESCE(im_enter.transaction_at, bu.created_at)) <= ?";
        $params[] = $toDate;
    }
    if ($bgFilter !== '') {
        $where[] = "COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) = ?";
        $params[] = $bgFilter;
    }
    if ($outcome === 'approved') {
        $where[] = "im_res.to_status = 'Available'";
    } elseif ($outcome === 'rejected') {
        $where[] = "im_res.to_status = 'Discarded'";
    } elseif ($outcome === 'pending') {
        $where[] = "bu.inventory_status = 'Testing Pending'";
    }
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = "(d.full_name LIKE ? OR bu.barcode LIKE ? OR bu.unit_code LIKE ? OR COALESCE(bu.notes, '') LIKE ? OR COALESCE(u_enter.full_name, '') LIKE ? OR COALESCE(u_res.full_name, '') LIKE ?)";
        array_push($params, $like, $like, $like, $like, $like, $like);
    }

    $whereSql = implode(' AND ', $where);
    $sql = "SELECT bu.id AS unit_id, bu.unit_code, bu.barcode,
                   COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) AS blood_group,
                   bu.inventory_status AS current_status,
                   bu.expiry_date, bu.collection_datetime, bu.created_at, bu.notes,
                   d.full_name AS supplier_name, d.donor_type,
                   bc.short_code AS comp_code,
                   COALESCE(im_enter.transaction_at, bu.created_at) AS pending_at,
                   COALESCE(u_enter.full_name, 'System') AS pending_by,
                   im_res.transaction_at AS resolved_at,
                   im_res.to_status AS resolved_status,
                   im_res.reference_type AS resolved_ref,
                   u_res.full_name AS resolved_by
            FROM blood_units bu
            INNER JOIN donors d ON d.id = bu.donor_id
            INNER JOIN blood_components bc ON bc.id = bu.component_id
            LEFT JOIN inventory_movements im_enter ON im_enter.id = (
                SELECT MAX(im1.id) FROM inventory_movements im1
                WHERE im1.blood_unit_id = bu.id AND im1.to_status = 'Testing Pending'
                  AND im1.reference_type = 'purchase'
            )
            LEFT JOIN users u_enter ON u_enter.id = COALESCE(im_enter.user_id, bu.collection_staff_id)
            LEFT JOIN inventory_movements im_res ON im_res.id = (
                SELECT MAX(im2.id) FROM inventory_movements im2
                WHERE im2.blood_unit_id = bu.id AND im2.from_status = 'Testing Pending'
                  AND im2.to_status IN ('Available', 'Discarded')
                  AND im2.reference_type IN ('pending_approval', 'pending_rejection')
            )
            LEFT JOIN users u_res ON u_res.id = im_res.user_id
            WHERE {$whereSql}
            ORDER BY COALESCE(im_enter.transaction_at, bu.created_at) DESC, bu.id DESC
            LIMIT {$limit}";

    return db_fetch_all($sql, $params);
}


/**
 * Safely delete an existing uploaded Blood Bank logo file.
 */
function bbms_delete_logo_file(string $relPath): void
{
    $rel = ltrim(trim($relPath), '/');
    if ($rel === '' || str_starts_with($rel, 'data:image/') || str_contains($rel, '..')) {
        return;
    }
    if (!str_starts_with($rel, 'assets/uploads/bbms_logo_') && !str_starts_with($rel, 'storage/uploads/bbms_logo_')) {
        return;
    }
    $full = APP_ROOT . '/' . $rel;
    if (is_file($full)) {
        @unlink($full);
    }
}

/**
 * Compact an image into a data URI (<= 60 KB) via GD as a fallback when upload dirs are read-only.
 */
function bbms_encode_logo_data_uri(string $tmpFile): ?string
{
    $raw = @file_get_contents($tmpFile);
    if ($raw === false) {
        return null;
    }
    $info = @getimagesize($tmpFile);
    $mime = is_array($info) ? (string)($info['mime'] ?? '') : '';
    if (strlen($raw) <= 42000 && in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
        return 'data:' . $mime . ';base64,' . base64_encode($raw);
    }
    if (!function_exists('imagecreatefromstring')) {
        return null;
    }
    $src = @imagecreatefromstring($raw);
    if (!$src) {
        return null;
    }
    $origW = imagesx($src);
    $origH = imagesy($src);
    $maxDim = 240;
    $scale = min(1.0, $maxDim / max(1, $origW), $maxDim / max(1, $origH));
    $newW = max(1, (int)round($origW * $scale));
    $newH = max(1, (int)round($origH * $scale));

    $dst = imagecreatetruecolor($newW, $newH);
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
    imagefilledrectangle($dst, 0, 0, $newW, $newH, $transparent);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
    imagedestroy($src);

    ob_start();
    imagepng($dst, null, 9);
    $pngBytes = (string)ob_get_clean();
    if ($pngBytes !== '' && strlen($pngBytes) <= 44000) {
        imagedestroy($dst);
        return 'data:image/png;base64,' . base64_encode($pngBytes);
    }

    // Flatten to white background JPEG if PNG is still larger than TEXT column limit
    $jpgCanvas = imagecreatetruecolor($newW, $newH);
    $white = imagecolorallocate($jpgCanvas, 255, 255, 255);
    imagefilledrectangle($jpgCanvas, 0, 0, $newW, $newH, $white);
    imagecopy($jpgCanvas, $dst, 0, 0, 0, 0, $newW, $newH);
    imagedestroy($dst);

    foreach ([82, 70, 55] as $q) {
        ob_start();
        imagejpeg($jpgCanvas, null, $q);
        $jpgBytes = (string)ob_get_clean();
        if ($jpgBytes !== '' && strlen($jpgBytes) <= 44000) {
            imagedestroy($jpgCanvas);
            return 'data:image/jpeg;base64,' . base64_encode($jpgBytes);
        }
    }
    imagedestroy($jpgCanvas);
    return null;
}

/**
 * Validate and store an uploaded Blood Bank logo image (PNG/JPG/GIF/WebP, max 2 MB).
 * Prefers compact DB-stored data URI so logos persist across deployments/backups, and falls back to assets/uploads/ or storage/uploads/.
 */
function bbms_handle_logo_upload(array $file, string $oldRelPath = ''): string
{
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Logo upload failed (error code ' . $err . ').');
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException('Invalid uploaded logo file.');
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 2 * 1024 * 1024) {
        throw new RuntimeException('Logo file must be under 2 MB.');
    }

    $info = @getimagesize($tmp);
    $mime = is_array($info) ? (string)($info['mime'] ?? '') : '';
    $extMap = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];
    if (!isset($extMap[$mime])) {
        throw new RuntimeException('Logo must be a valid PNG, JPG, GIF, or WebP image.');
    }

    // Prefer compact DB-stored data URI so logo renders reliably across local/live syncs & PDF export
    $dataUri = bbms_encode_logo_data_uri($tmp);
    if ($dataUri !== null) {
        if ($oldRelPath !== '') {
            bbms_delete_logo_file($oldRelPath);
        }
        return $dataUri;
    }

    $fileName = 'bbms_logo_' . bin2hex(random_bytes(6)) . '.' . $extMap[$mime];
    $candidates = ['assets/uploads', 'storage/uploads'];

    foreach ($candidates as $relDir) {
        $absDir = APP_ROOT . '/' . $relDir;
        if (!is_dir($absDir)) {
            @mkdir($absDir, 0775, true);
        }
        if (!is_dir($absDir) || !is_writable($absDir)) {
            continue;
        }
        if ($relDir === 'assets/uploads') {
            $htaccessPath = $absDir . '/.htaccess';
            if (!is_file($htaccessPath)) {
                @file_put_contents(
                    $htaccessPath,
                    "<FilesMatch \"\\.(php|phtml|phar|cgi|pl|py|sh)$\">\n    Require all denied\n</FilesMatch>\n"
                );
            }
        }
        $destPath = $absDir . '/' . $fileName;
        if (@move_uploaded_file($tmp, $destPath) || @copy($tmp, $destPath)) {
            if ($oldRelPath !== '') {
                bbms_delete_logo_file($oldRelPath);
            }
            return $relDir . '/' . $fileName;
        }
    }

    throw new RuntimeException('Upload folder is not writable. Please allow write permission on assets/uploads/ or storage/uploads/.');
}

/**
 * Ensure consumable_items and consumable_movements tables exist and seed default CPD Bag & Screening Kits once.
 */
function bbms_consumables_ensure(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $conn = db();
    $conn->query(
        "CREATE TABLE IF NOT EXISTS `consumable_items` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `item_name` VARCHAR(120) NOT NULL,
          `category` VARCHAR(60) NOT NULL DEFAULT 'Screening Kit',
          `unit_label` VARCHAR(30) NOT NULL DEFAULT 'Pcs',
          `quantity` INT NOT NULL DEFAULT 0,
          `low_threshold` INT NOT NULL DEFAULT 10,
          `sort_order` INT NOT NULL DEFAULT 0,
          `is_active` TINYINT(1) NOT NULL DEFAULT 1,
          `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
          `created_by` INT UNSIGNED DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_cons_active` (`is_deleted`, `is_active`, `sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $conn->query(
        "CREATE TABLE IF NOT EXISTS `consumable_movements` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `consumable_id` INT UNSIGNED NOT NULL,
          `movement_type` ENUM('Opening','Stock In','Used','Adjustment') NOT NULL DEFAULT 'Stock In',
          `qty_change` INT NOT NULL,
          `qty_after` INT NOT NULL,
          `notes` VARCHAR(255) DEFAULT NULL,
          `user_id` INT UNSIGNED DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_cons_mov_item` (`consumable_id`, `id`),
          CONSTRAINT `fk_cons_mov_item` FOREIGN KEY (`consumable_id`) REFERENCES `consumable_items` (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    if ((int)db_fetch_val("SELECT COUNT(*) FROM consumable_items") === 0) {
        $defaults = [
            ['CPD Bag 250 mL', 'Blood Bag',     'Bags', 0, 10, 1],
            ['CPD Bag 500 mL', 'Blood Bag',     'Bags', 0, 10, 2],
            ['Tota Bag',       'Blood Bag',     'Bags', 0, 10, 3],
            ['HBsAg Kit',      'Screening Kit', 'Kits', 0, 10, 4],
            ['HCV Kit',        'Screening Kit', 'Kits', 0, 10, 5],
            ['HIV Kit',        'Screening Kit', 'Kits', 0, 10, 6],
            ['Malaria Kit',    'Screening Kit', 'Kits', 0, 10, 7],
            ['Syphilis Kit',   'Screening Kit', 'Kits', 0, 10, 8],
        ];
        foreach ($defaults as $d) {
            db_insert(
                "INSERT INTO consumable_items (item_name, category, unit_label, quantity, low_threshold, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?)",
                $d
            );
        }
    } else {
        // Non-destructive upgrade on existing DBs: classify CPD Bag into 250 mL, 500 mL & Tota Bag
        $oldCpd = db_fetch_one("SELECT id FROM consumable_items WHERE is_deleted = 0 AND LOWER(TRIM(item_name)) = 'cpd bag' LIMIT 1");
        $has500 = db_fetch_one("SELECT id FROM consumable_items WHERE is_deleted = 0 AND LOWER(TRIM(item_name)) = 'cpd bag 500 ml' LIMIT 1");
        if ($oldCpd && !$has500) {
            db_exec("UPDATE consumable_items SET item_name = 'CPD Bag 500 mL', sort_order = 2 WHERE id = ?", [(int)$oldCpd['id']], 'i');
        }
        $standardOrder = [
            'cpd bag 250 ml' => ['CPD Bag 250 mL', 'Blood Bag',     'Bags', 1, true],
            'cpd bag 500 ml' => ['CPD Bag 500 mL', 'Blood Bag',     'Bags', 2, true],
            'tota bag'       => ['Tota Bag',       'Blood Bag',     'Bags', 3, true],
            'hbsag kit'      => ['HBsAg Kit',      'Screening Kit', 'Kits', 4, false],
            'hcv kit'        => ['HCV Kit',        'Screening Kit', 'Kits', 5, false],
            'hiv kit'        => ['HIV Kit',        'Screening Kit', 'Kits', 6, false],
            'malaria kit'    => ['Malaria Kit',    'Screening Kit', 'Kits', 7, false],
            'syphilis kit'   => ['Syphilis Kit',   'Screening Kit', 'Kits', 8, false],
            'anti sera'      => ['Anti Sera',      'Reagent',       'Packs', 9, false],
        ];
        $rows = db_fetch_all("SELECT id, item_name, sort_order FROM consumable_items WHERE is_deleted = 0");
        $byName = [];
        foreach ($rows as $row) {
            $k = strtolower(trim((string)$row['item_name']));
            $byName[$k] = $row;
            if (!isset($standardOrder[$k]) && (int)$row['sort_order'] <= 9) {
                db_exec("UPDATE consumable_items SET sort_order = ? WHERE id = ?", [10 + (int)$row['id'], (int)$row['id']], 'ii');
            }
        }
        foreach ($standardOrder as $key => [$label, $cat, $unit, $ord, $seedIfMissing]) {
            if (isset($byName[$key])) {
                if ((int)$byName[$key]['sort_order'] !== $ord) {
                    db_exec("UPDATE consumable_items SET sort_order = ? WHERE id = ?", [$ord, (int)$byName[$key]['id']], 'ii');
                }
            } elseif ($seedIfMissing) {
                db_insert(
                    "INSERT INTO consumable_items (item_name, category, unit_label, quantity, low_threshold, sort_order)
                     VALUES (?, ?, ?, 0, 10, ?)",
                    [$label, $cat, $unit, $ord]
                );
            }
        }
    }
}

function bbms_get_consumables(): array
{
    bbms_consumables_ensure();
    return db_fetch_all(
        "SELECT * FROM consumable_items
         WHERE is_deleted = 0 AND is_active = 1
         ORDER BY sort_order ASC, id ASC"
    );
}

function bbms_add_consumable_item(string $name, string $category, string $unitLabel, int $openingQty, int $lowThreshold, int $uid): int
{
    bbms_consumables_ensure();
    $name = trim(preg_replace('/\s+/', ' ', $name));
    if ($name === '') {
        throw new RuntimeException('Please enter Consumable Item Name.');
    }
    $dup = db_fetch_one(
        "SELECT id FROM consumable_items WHERE is_deleted = 0 AND LOWER(TRIM(item_name)) = LOWER(?) LIMIT 1",
        [$name]
    );
    if ($dup) {
        throw new RuntimeException("Item '{$name}' already exists in Consumable Items. Use + Add Stock on its row.");
    }

    $category = trim($category) !== '' ? trim($category) : 'Other';
    $unitLabel = trim($unitLabel) !== '' ? trim($unitLabel) : 'Pcs';
    $openingQty = max(0, $openingQty);
    $lowThreshold = max(0, $lowThreshold);
    $nextOrder = ((int)db_fetch_val("SELECT COALESCE(MAX(sort_order), 0) FROM consumable_items")) + 1;

    db_begin();
    try {
        $cid = db_insert(
            "INSERT INTO consumable_items (item_name, category, unit_label, quantity, low_threshold, sort_order, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$name, $category, $unitLabel, $openingQty, $lowThreshold, $nextOrder, $uid]
        );
        if ($openingQty > 0) {
            db_insert(
                "INSERT INTO consumable_movements (consumable_id, movement_type, qty_change, qty_after, notes, user_id)
                 VALUES (?, 'Opening', ?, ?, 'Opening stock added', ?)",
                [$cid, $openingQty, $openingQty, $uid]
            );
        }
        audit_log('CONSUMABLE_CREATED', 'inventory', $cid, $name, null, ['qty' => $openingQty, 'category' => $category]);
        db_commit();
        return $cid;
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}


function bbms_adjust_consumable_stock(int $itemId, string $mode, int $qty, string $notes, int $uid): array
{
    bbms_consumables_ensure();
    if ($qty <= 0) {
        throw new RuntimeException('Quantity must be at least 1.');
    }
    $notes = trim($notes);

    db_begin();
    try {
        $item = db_fetch_one("SELECT * FROM consumable_items WHERE id = ? AND is_deleted = 0 FOR UPDATE", [$itemId], 'i');
        if (!$item) {
            throw new RuntimeException('Consumable item not found.');
        }

        $oldQty = (int)$item['quantity'];
        if ($mode === 'in') {
            $newQty = $oldQty + $qty;
            $delta = $qty;
            $movType = 'Stock In';
        } elseif ($mode === 'out') {
            if ($qty > $oldQty) {
                throw new RuntimeException("Cannot deduct {$qty} from '{$item['item_name']}' (only {$oldQty} in stock).");
            }
            $newQty = $oldQty - $qty;
            $delta = -$qty;
            $movType = 'Used';
        } else {
            throw new RuntimeException('Invalid stock adjustment mode.');
        }

        db_exec("UPDATE consumable_items SET quantity = ? WHERE id = ?", [$newQty, $itemId], 'ii');
        db_insert(
            "INSERT INTO consumable_movements (consumable_id, movement_type, qty_change, qty_after, notes, user_id)
             VALUES (?, ?, ?, ?, ?, ?)",
            [$itemId, $movType, $delta, $newQty, ($notes !== '' ? $notes : null), $uid]
        );
        audit_log('CONSUMABLE_STOCK_' . strtoupper($mode), 'inventory', $itemId, (string)$item['item_name'], ['qty' => $oldQty], ['qty' => $newQty]);
        db_commit();

        return ['name' => $item['item_name'], 'old_qty' => $oldQty, 'new_qty' => $newQty, 'unit' => $item['unit_label']];
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}


/**
 * Ensure separation_only_logs table exists (zero manual migration needed).
 */
function bbms_separation_ensure(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    db()->query(
        "CREATE TABLE IF NOT EXISTS `separation_only_logs` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `sep_code` VARCHAR(32) NOT NULL,
          `hospital_id` INT UNSIGNED NOT NULL,
          `hospital_name` VARCHAR(160) NOT NULL,
          `patient_name` VARCHAR(160) DEFAULT NULL,
          `blood_group` VARCHAR(10) DEFAULT NULL,
          `quantity` INT UNSIGNED NOT NULL DEFAULT 1,
          `issued_components` VARCHAR(120) DEFAULT NULL,
          `reserved_components` VARCHAR(120) DEFAULT NULL,
          `fee_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
          `payment_method` VARCHAR(50) NOT NULL DEFAULT 'Cash',
          `issue_id` INT UNSIGNED DEFAULT NULL,
          `invoice_id` INT UNSIGNED DEFAULT NULL,
          `remarks` TEXT DEFAULT NULL,
          `created_by` INT UNSIGNED DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_sep_hosp` (`hospital_id`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $sepCols = array_column(db_fetch_all("SHOW COLUMNS FROM `separation_only_logs`"), 'Field');
    if (!in_array('patient_name', $sepCols, true)) {
        db()->query("ALTER TABLE `separation_only_logs` ADD COLUMN `patient_name` VARCHAR(160) DEFAULT NULL AFTER `hospital_name`");
    }
}

/**
 * Process a Separation Only order:
 * - Issued components (PCV/FFP/PLT) are logged as Issued to the Hospital.
 * - Reserved components (PCV/FFP/PLT) are added directly to Available Stock.
 * - Payment (Cash, Bank Transfer, Due) creates Invoice & Receipt (linking Due to Hospital Khata).
 */
function bbms_process_separation_only(array $input, int $uid): array
{
    bbms_separation_ensure();

    $hospitalIdSel = (int)($input['hospital_id'] ?? 0);
    $customHospitalName = trim((string)($input['custom_hospital_name'] ?? ''));
    $customHospitalPhone = trim((string)($input['custom_hospital_phone'] ?? ''));
    $bloodGroup = trim((string)($input['blood_group'] ?? ''));
    $qty = max(1, min(50, (int)($input['quantity'] ?? 1)));
    $issuedList = array_values(array_intersect(['PCV', 'FFP', 'PLT'], array_map('strtoupper', (array)($input['issue_components'] ?? []))));
    $reservedList = array_values(array_intersect(['PCV', 'FFP', 'PLT'], array_map('strtoupper', (array)($input['reserved_components'] ?? []))));
    $feeAmount = max(0.0, round((float)($input['fee_amount'] ?? 0), 2));
    $paymentMethod = trim((string)($input['payment_method'] ?? 'Cash'));
    $remarks = trim((string)($input['remarks'] ?? ''));
    $receivedBy = trim((string)($input['received_by'] ?? ''));

    if (empty($issuedList) && empty($reservedList)) {
        throw new RuntimeException('Please select at least one component under Issue or Reserved (PCV, FFP, or PLT).');
    }

    $validGroups = get_blood_groups();
    if ($bloodGroup !== '' && !in_array($bloodGroup, $validGroups, true)) {
        throw new RuntimeException('Please select a valid Blood Group or leave as General.');
    }

    $needsGroupForNonFfp = false;
    foreach ($reservedList as $rc) {
        if ($rc !== 'FFP') {
            $needsGroupForNonFfp = true;
        }
    }
    if ($needsGroupForNonFfp && $bloodGroup === '') {
        throw new RuntimeException('Please select a Blood Group when reserving PCV or PLT into Available Stock.');
    }

    // Map PCV -> PRBC, FFP -> FFP, PLT -> PLT
    $compDbCodes = ['PCV' => 'PRBC', 'FFP' => 'FFP', 'PLT' => 'PLT'];
    $compRows = [];
    foreach (db_fetch_all("SELECT * FROM blood_components WHERE is_deleted = 0 AND code IN ('PRBC','FFP','PLT')") as $cr) {
        $compRows[$cr['code']] = $cr;
    }
    foreach ($compDbCodes as $alias => $dbCode) {
        if (empty($compRows[$dbCode])) {
            throw new RuntimeException("Blood component '{$dbCode}' is not configured in blood_components.");
        }
    }

    $locMap = [];
    foreach (db_fetch_all("SELECT id, location_code FROM storage_locations WHERE is_deleted = 0") as $sl) {
        $locMap[$sl['location_code']] = (int)$sl['id'];
    }
    $mainLocId = bbms_get_main_available_location_id();

    db_begin();
    try {
        if ($customHospitalName !== '') {
            $hospRow = bbms_create_or_update_quick_hospital($customHospitalName, $customHospitalPhone, $uid);
            $hospitalId = (int)$hospRow['id'];
            $hospName = (string)$hospRow['hospital_name'];
        } elseif ($hospitalIdSel > 0) {
            $hospRow = db_fetch_one("SELECT * FROM hospitals WHERE id = ? AND is_deleted = 0", [$hospitalIdSel], 'i');
            if (!$hospRow) {
                throw new RuntimeException('Selected Hospital was not found.');
            }
            $hospitalId = (int)$hospRow['id'];
            $hospName = (string)$hospRow['hospital_name'];
        } else {
            throw new RuntimeException('Please select or enter a Hospital Name.');
        }

        $anchorBg = $bloodGroup !== '' ? $bloodGroup : 'FFP';
        $patientId = bbms_get_or_create_hospital_account_patient($hospitalId, $anchorBg, $uid);
        $donorId = bbms_get_or_create_purchase_donor('Separation Service (' . $hospName . ')');
        $donCode = next_document_number('donation');
        $donId = db_insert(
            "INSERT INTO donations (donation_code, donor_id, donation_date, donation_time, donation_type, collection_location, collection_staff_id, medical_officer_id, status, reaction_recorded, notes, created_by)
             VALUES (?, ?, CURDATE(), CURTIME(), 'Separation Only', ?, ?, ?, 'Collected', 1, ?, ?)",
            [$donCode, $donorId, $hospName, $uid, $uid, $remarks ?: 'Separation Only bring-in', $uid]
        );

        $sepCode = 'SEP-' . date('y') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $receiverName = $receivedBy !== '' ? $receivedBy : $hospName;

        $createSepUnit = function (string $alias, string $status) use (
            $compDbCodes, $compRows, $locMap, $mainLocId, $bloodGroup, $donId, $donorId, $hospName, $remarks, $uid, $sepCode
        ): array {
            $dbCode = $compDbCodes[$alias];
            $comp = $compRows[$dbCode];
            $shelfDays = max(1, (int)($comp['default_shelf_life_days'] ?? 35));
            $expDate = date('Y-m-d', strtotime("+{$shelfDays} days"));

            // Keep FFP completely separate from the 8 blood group tiles
            $unitBg = ($alias === 'FFP') ? 'FFP' : ($bloodGroup !== '' ? $bloodGroup : 'N/A');
            $abo = ($unitBg === 'FFP' || $unitBg === 'N/A') ? $unitBg : preg_replace('/[+-]/', '', $unitBg);
            $rh = ($unitBg === 'FFP') ? 'Plasma' : (($unitBg === 'N/A') ? 'N/A' : (str_ends_with($unitBg, '-') ? 'Negative' : 'Positive'));

            $locId = ($alias === 'FFP')
                ? ($locMap['FRZ-01'] ?? $mainLocId)
                : (($alias === 'PLT') ? ($locMap['PLT-01'] ?? $mainLocId) : $mainLocId);

            do {
                $bagCode = 'NOBAG-' . date('y') . '-' . strtoupper(bin2hex(random_bytes(4)));
                $dup = db_fetch_val("SELECT id FROM blood_units WHERE barcode = ? OR unit_code = ? LIMIT 1", [$bagCode, $bagCode]);
            } while ($dup);

            $qr = json_encode(['unit' => $bagCode, 'sep' => $sepCode, 'comp' => $alias, 'bg' => $unitBg, 'exp' => $expDate]);
            $noteTxt = "Separation Only ({$sepCode}) — {$hospName} [{$alias}: {$status}]" . ($remarks !== '' ? " | {$remarks}" : '');

            $unitId = db_insert(
                "INSERT INTO blood_units
                 (unit_code, barcode, qr_data, donation_id, donor_id, component_id, is_component, collection_datetime, collection_staff_id, bag_type, anticoagulant_type, volume_ml, initial_blood_group, confirmed_blood_group, abo_group, rh_factor, group_status, testing_status, processing_status, inventory_status, storage_location_id, expiry_date, is_quarantined, quarantine_reason, approved_by, approved_at, notes)
                 VALUES (?, ?, ?, ?, ?, ?, 1, NOW(), ?, 'Separated Bag', 'CPDA-1', 200, ?, ?, ?, ?, 'Confirmed', 'Approved', 'Not Applicable', ?, ?, ?, 0, NULL, ?, NOW(), ?)",
                [
                    $bagCode, $bagCode, $qr, $donId, $donorId, (int)$comp['id'], $uid,
                    $unitBg, $unitBg, $abo, $rh, $status, $locId, $expDate, $uid, $noteTxt,
                ]
            );

            return [
                'unit_id' => $unitId,
                'barcode' => $bagCode,
                'component_id' => (int)$comp['id'],
                'comp_name' => (string)$comp['name'],
                'blood_group' => $unitBg,
                'expiry_date' => $expDate,
                'location_id' => $locId,
                'alias' => $alias,
            ];
        };

        $reservedCreated = [];
        $issuedCreated = [];

        for ($q = 0; $q < $qty; $q++) {
            foreach ($reservedList as $rAlias) {
                $u = $createSepUnit($rAlias, 'Available');
                record_inventory_movement([
                    'blood_unit_id' => $u['unit_id'],
                    'from_status' => null,
                    'to_status' => 'Available',
                    'from_location_id' => null,
                    'to_location_id' => $u['location_id'],
                    'transaction_type' => 'Processing',
                    'reference_type' => 'separation_only',
                    'reference_id' => $donId,
                    'reference_code' => $sepCode,
                    'reason' => "Separation Only ({$hospName}) — Reserved {$rAlias} added to Available Stock",
                ]);
                $reservedCreated[] = $u;
            }
            foreach ($issuedList as $iAlias) {
                $u = $createSepUnit($iAlias, 'Issued');
                record_inventory_movement([
                    'blood_unit_id' => $u['unit_id'],
                    'from_status' => null,
                    'to_status' => 'Issued',
                    'from_location_id' => null,
                    'to_location_id' => $u['location_id'],
                    'transaction_type' => 'Issue',
                    'reference_type' => 'separation_only',
                    'reference_id' => $donId,
                    'reference_code' => $sepCode,
                    'reason' => "Separation Only ({$hospName}) — {$iAlias} issued back to Hospital",
                ]);
                $issuedCreated[] = $u;
            }
        }

        $issueId = null;
        $invoiceId = null;

        if (!empty($issuedCreated) || $feeAmount > 0) {
            $firstCompId = !empty($issuedCreated)
                ? (int)$issuedCreated[0]['component_id']
                : (int)$compRows[$compDbCodes[$reservedList[0]]]['id'];
            $reqCode = next_document_number('request');
            $reqUnits = max(1, count($issuedCreated));
            $reqId = db_insert(
                "INSERT INTO blood_requests (request_code, request_datetime, hospital_id, patient_id, blood_group, component_id, units_requested, units_fulfilled, required_datetime, priority, doctor_name, clinical_indication, special_requirements, requested_by_name, approval_status, status, approved_by, approved_at, remarks, created_by)
                 VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, NOW(), 'Routine', 'Hospital Order', 'Separation Only Service', 'Separation Only', ?, 'Approved', 'Fulfilled', ?, NOW(), ?, ?)",
                [$reqCode, $hospitalId, $patientId, $anchorBg, $firstCompId, $reqUnits, $reqUnits, $receiverName, $uid, $remarks, $uid]
            );

            $issueCode = next_document_number('issue');
            $voucherNo = next_document_number('voucher');
            $issueId = db_insert(
                "INSERT INTO blood_issues (issue_code, voucher_number, request_id, patient_id, hospital_id, issue_datetime, issued_by, received_by, transport_details, status, notes)
                 VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, 'Component Separation Service', 'Issued', ?)",
                [$issueCode, $voucherNo, $reqId, $patientId, $hospitalId, $uid, $receiverName, $remarks ?: $sepCode]
            );

            foreach ($issuedCreated as $iu) {
                db_insert(
                    "INSERT INTO blood_issue_items (issue_id, blood_unit_id, crossmatch_id, component_id, blood_group, unit_barcode, quantity, expiry_date)
                     VALUES (?, ?, NULL, ?, ?, ?, 1, ?)",
                    [$issueId, $iu['unit_id'], $iu['component_id'], $iu['blood_group'], $iu['barcode'], $iu['expiry_date']]
                );
            }

            if ($feeAmount > 0) {
                $isDue = (stripos($paymentMethod, 'Due') !== false);
                $paidAmt = $isDue ? 0.0 : $feeAmount;
                $balAmt = $isDue ? $feeAmount : 0.0;
                $invStatus = $isDue ? 'Unpaid' : 'Paid';
                $invNo = next_document_number('invoice');
                $invNotes = trim(($isDue ? '[Payment: Due] ' : "[Payment: {$paymentMethod}] ") . "Separation Only ({$sepCode}) " . $remarks);
                $invoiceId = db_insert(
                    "INSERT INTO invoices (invoice_number, invoice_date, hospital_id, patient_id, request_id, issue_id, subtotal, discount_amount, tax_amount, total_amount, paid_amount, balance_amount, status, notes, created_by)
                     VALUES (?, CURDATE(), ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?)",
                    [$invNo, $hospitalId, $patientId, $reqId, $issueId, $feeAmount, $feeAmount, $paidAmt, $balAmt, $invStatus, $invNotes, $uid]
                );
                $descParts = [];
                if (!empty($issuedList)) $descParts[] = 'Issued: ' . implode(', ', $issuedList);
                if (!empty($reservedList)) $descParts[] = 'Reserved: ' . implode(', ', $reservedList);
                $invDesc = "Separation Only ({$qty} bag(s)) — " . implode(' | ', $descParts);
                db_insert(
                    "INSERT INTO invoice_items (invoice_id, item_type, description, blood_unit_id, quantity, unit_price, line_total)
                     VALUES (?, 'Service Fee', ?, NULL, ?, ?, ?)",
                    [$invoiceId, $invDesc, $qty, round($feeAmount / $qty, 2), $feeAmount]
                );
                if ($paidAmt > 0) {
                    $rcptNo = next_document_number('receipt');
                    db_insert(
                        "INSERT INTO payments (receipt_number, invoice_id, hospital_id, payment_date, payment_method, amount, payment_type, notes, received_by, status)
                         VALUES (?, ?, ?, CURDATE(), ?, ?, 'Invoice Payment', ?, ?, 'Completed')",
                        [$rcptNo, $invoiceId, $hospitalId, $paymentMethod, $paidAmt, "Separation Only ({$sepCode})", $uid]
                    );
                }
            }
        }

        $sepPatientName = mb_substr(trim((string)($input['patient_name'] ?? '')), 0, 160);
        db_insert(
            "INSERT INTO separation_only_logs (sep_code, hospital_id, hospital_name, patient_name, blood_group, quantity, issued_components, reserved_components, fee_amount, payment_method, issue_id, invoice_id, remarks, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $sepCode,
                $hospitalId,
                $hospName,
                $sepPatientName !== '' ? $sepPatientName : null,
                $bloodGroup !== '' ? $bloodGroup : null,
                $qty,
                implode(', ', $issuedList),
                implode(', ', $reservedList),
                $feeAmount,
                $paymentMethod,
                $issueId,
                $invoiceId,
                $remarks !== '' ? $remarks : null,
                $uid,
            ]
        );

        audit_log('SEPARATION_ONLY_RECORDED', 'components', $donId, $sepCode, null, [
            'hospital' => $hospName,
            'qty' => $qty,
            'issued' => $issuedList,
            'reserved' => $reservedList,
            'reserved_units' => count($reservedCreated),
            'fee' => $feeAmount,
            'payment' => $paymentMethod,
        ]);

        db_commit();
        return [
            'sep_code' => $sepCode,
            'hospital_name' => $hospName,
            'qty' => $qty,
            'issued_count' => count($issuedCreated),
            'reserved_count' => count($reservedCreated),
            'issued_list' => $issuedList,
            'reserved_list' => $reservedList,
            'issue_id' => $issueId,
            'invoice_id' => $invoiceId,
            'fee_amount' => $feeAmount,
            'payment_method' => $paymentMethod,
        ];
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}


function bbms_ensure_issue_donor_overrides_table(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    db()->query(
        "CREATE TABLE IF NOT EXISTS `issue_unit_donor_overrides` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `issue_id` INT UNSIGNED NOT NULL,
            `blood_unit_id` INT UNSIGNED NOT NULL,
            `donor_name` VARCHAR(150) DEFAULT NULL,
            `donor_age_sex` VARCHAR(40) DEFAULT NULL,
            `donor_blood_group` VARCHAR(15) DEFAULT NULL,
            `bag_number` VARCHAR(64) DEFAULT NULL,
            `component_label` VARCHAR(40) DEFAULT NULL,
            `volume_ml` INT UNSIGNED DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_iudo_issue_unit` (`issue_id`, `blood_unit_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $cols = db_fetch_all("SHOW COLUMNS FROM `issue_unit_donor_overrides`");
    $colNames = array_column($cols, 'Field');
    if (!in_array('component_label', $colNames, true)) {
        db()->query("ALTER TABLE `issue_unit_donor_overrides` ADD COLUMN `component_label` VARCHAR(40) DEFAULT NULL AFTER `bag_number`");
    }
    if (!in_array('volume_ml', $colNames, true)) {
        db()->query("ALTER TABLE `issue_unit_donor_overrides` ADD COLUMN `volume_ml` INT UNSIGNED DEFAULT NULL AFTER `component_label`");
    }
}

function bbms_ensure_receiver_relation_column(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $col = db_fetch_one("SHOW COLUMNS FROM `blood_issues` LIKE 'receiver_relation'");
    if (!$col) {
        db()->query("ALTER TABLE `blood_issues` ADD COLUMN `receiver_relation` VARCHAR(80) NULL DEFAULT NULL AFTER `receiver_id_no`");
    }
}

function bbms_ensure_issue_report_patient_columns(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $cols = array_column(db_fetch_all("SHOW COLUMNS FROM `blood_issues`"), 'Field');
    $defs = [
        'report_patient_name' => "VARCHAR(150) NULL DEFAULT NULL",
        'report_patient_age_sex' => "VARCHAR(40) NULL DEFAULT NULL",
        'report_patient_bg' => "VARCHAR(15) NULL DEFAULT NULL",
        'report_hospital_name' => "VARCHAR(150) NULL DEFAULT NULL",
        'report_crossmatch' => "VARCHAR(80) NULL DEFAULT NULL",
    ];
    foreach ($defs as $c => $sqlType) {
        if (!in_array($c, $cols, true)) {
            db()->query("ALTER TABLE `blood_issues` ADD COLUMN `{$c}` {$sqlType}");
        }
    }
}

/**
 * Resolve optional separate Billing Party Khata (e.g. Jinnah B.B) while keeping actual Patient & Admitted Hospital for Cross-Match Report.
 */
function bbms_resolve_bill_party_context(
    array $post,
    int $reportHospitalId,
    string $reportPatientName,
    string $reportAgeSex,
    string $reportPatientBg,
    int $uid
): array {
    $billRaw = trim((string)($post['bill_party_hospital_id'] ?? '0'));
    $customBillName = trim((string)($post['custom_bill_party_name'] ?? ''));
    $billHospitalId = 0;
    if ($billRaw === '__custom__' && $customBillName !== '') {
        $billHospitalId = bbms_get_or_create_custom_hospital($customBillName);
    } elseif ($billRaw !== '' && $billRaw !== '0' && ctype_digit($billRaw) && (int)$billRaw > 0) {
        $billHospitalId = (int)$billRaw;
    }
    if ($billHospitalId <= 0) {
        return ['has_bill_party' => false];
    }
    $billHosp = db_fetch_one("SELECT id, hospital_name FROM hospitals WHERE id = ? AND is_deleted = 0", [$billHospitalId], 'i');
    if (!$billHosp) {
        throw new RuntimeException('Please select a valid Bill To / Party Khata account.');
    }
    $repHospName = trim((string)(db_fetch_val("SELECT hospital_name FROM hospitals WHERE id = ? LIMIT 1", [$reportHospitalId], 'i') ?: ''));
    $billPatientId = bbms_get_or_create_hospital_account_patient($billHospitalId, $reportPatientBg, $uid);
    return [
        'has_bill_party' => true,
        'bill_hospital_id' => $billHospitalId,
        'bill_hospital_name' => (string)$billHosp['hospital_name'],
        'bill_patient_id' => $billPatientId,
        'report_patient_name' => $reportPatientName,
        'report_patient_age_sex' => $reportAgeSex,
        'report_patient_bg' => $reportPatientBg,
        'report_hospital_name' => $repHospName,
        'khata_ref_note' => 'Patient: ' . $reportPatientName . ($repHospName !== '' ? ' (' . $repHospName . ')' : ''),
    ];
}

/**
 * Return ABO/Rh recipient -> allowed donor blood groups map from Settings lookup.
 */
function bbms_compatibility_map(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $map = [];
    foreach (get_lookups('blood_group') as $r) {
        $code = strtoupper(trim((string)($r['item_code'] ?? '')));
        if ($code === '') {
            continue;
        }
        $allowed = $r['meta']['compatible_donor_groups'] ?? [$code];
        $map[$code] = array_values(array_unique(array_map(fn($x) => strtoupper(trim((string)$x)), (array)$allowed)));
    }
    $cache = $map;
    return $cache;
}

/**
 * Enforce blood group compatibility between recipient patient and donor/blood unit.
 */
function bbms_assert_blood_compatibility(string $patientBg, string $donorBg, string $contextLabel = 'Donor / Unit'): void
{
    $pBg = strtoupper(trim($patientBg));
    $dBg = strtoupper(trim($donorBg));
    if ($pBg === '' || $pBg === 'FFP' || $dBg === '' || $dBg === 'FFP') {
        return;
    }
    $map = bbms_compatibility_map();
    $allowed = $map[$pBg] ?? get_compatible_donor_groups($pBg);
    $allowedNorm = array_map(fn($x) => strtoupper(trim((string)$x)), $allowed);
    if (!in_array($dBg, $allowedNorm, true)) {
        $allowedDisp = implode(', ', array_map('format_blood_group', $allowedNorm));
        throw new RuntimeException(
            'Incompatible Blood Group! Patient (' . format_blood_group($pBg) . ') cannot receive '
            . $contextLabel . ' (' . format_blood_group($dBg) . '). Compatible groups: ' . $allowedDisp . '.'
        );
    }
}

function bbms_apply_bill_party_to_issue(int $issueId, array $ctx): void
{
    if (empty($ctx['has_bill_party']) || $issueId <= 0) {
        return;
    }
    bbms_ensure_issue_report_patient_columns();
    db_exec(
        "UPDATE blood_issues
         SET report_patient_name = ?, report_patient_age_sex = ?, report_patient_bg = ?, report_hospital_name = ?
         WHERE id = ?",
        [
            (string)($ctx['report_patient_name'] ?? ''),
            (string)($ctx['report_patient_age_sex'] ?? ''),
            (string)($ctx['report_patient_bg'] ?? ''),
            (string)($ctx['report_hospital_name'] ?? ''),
            $issueId,
        ],
        'ssssi'
    );
}

function bbms_save_issue_donor_override(int $issueId, int $unitId, array $data): void
{
    bbms_ensure_issue_donor_overrides_table();
    bbms_ensure_issue_share_columns();
    $name = trim((string)($data['donor_name'] ?? ''));
    $ageSex = trim((string)($data['donor_age_sex'] ?? ''));
    $bg = trim((string)($data['donor_blood_group'] ?? ''));
    $bag = trim((string)($data['bag_number'] ?? ''));
    $compLabel = trim((string)($data['component_label'] ?? ''));
    $volMl = (int)($data['volume_ml'] ?? 0);
    $volVal = $volMl > 0 ? $volMl : null;
    if ($name === '' && $ageSex === '' && $bg === '' && $bag === '' && $compLabel === '' && $volVal === null) {
        return;
    }
    db_exec(
        "INSERT INTO issue_unit_donor_overrides (issue_id, blood_unit_id, donor_name, donor_age_sex, donor_blood_group, bag_number, component_label, volume_ml)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           donor_name = VALUES(donor_name),
           donor_age_sex = VALUES(donor_age_sex),
           donor_blood_group = VALUES(donor_blood_group),
           bag_number = VALUES(bag_number),
           component_label = VALUES(component_label),
           volume_ml = VALUES(volume_ml)",
        [
            $issueId,
            $unitId,
            $name !== '' ? $name : null,
            $ageSex !== '' ? $ageSex : null,
            $bg !== '' ? $bg : null,
            $bag !== '' ? $bag : null,
            $compLabel !== '' ? $compLabel : null,
            $volVal,
        ],
        'iisssssi'
    );
}

function bbms_get_issue_donor_overrides(int $issueId): array
{
    bbms_ensure_issue_donor_overrides_table();
    bbms_ensure_issue_share_columns();
    $rows = db_fetch_all(
        "SELECT * FROM issue_unit_donor_overrides WHERE issue_id = ?",
        [$issueId],
        'i'
    );
    $map = [];
    foreach ($rows as $r) {
        $map[(int)$r['blood_unit_id']] = $r;
    }
    return $map;
}

function bbms_load_issue_form_data(): array
{
    bbms_ensure_receiver_relation_column();
    bbms_ensure_issue_report_patient_columns();
    $availableUnits = db_fetch_all(
        "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.collection_datetime, bu.expiry_date, bu.volume_ml,
                bu.notes AS unit_notes, bu.qr_data,
                bc.short_code AS comp_code, bc.name AS comp_name, bc.default_price,
                d.full_name AS donor_name, d.donor_code, d.gender AS donor_gender, d.dob AS donor_dob, d.donor_type,
                COALESCE(don.donation_type, '') AS donation_type, COALESCE(don.collection_location, '') AS collection_location
         FROM blood_units bu
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         INNER JOIN donors d ON d.id = bu.donor_id
         LEFT JOIN donations don ON don.id = bu.donation_id
         WHERE bu.is_deleted = 0 AND bu.inventory_status = 'Available' AND bu.testing_status = 'Approved'
           AND bu.is_quarantined = 0 AND bu.expiry_date >= CURDATE()
         ORDER BY DATE(bu.collection_datetime) ASC, bu.collection_datetime ASC, bu.expiry_date ASC, bu.id ASC"
    );
    foreach ($availableUnits as &$au) {
        $au['_method'] = bbms_unit_screening_method((int)$au['id']);
        $au['_price'] = bbms_calculate_unit_sale_price($au);
        $au['_bg'] = $au['confirmed_blood_group'] ?: $au['initial_blood_group'];
        $au['_bag_no'] = bbms_display_bag_no($au['barcode']);
        $au['_source'] = bbms_describe_unit_source([
            'donor_name' => $au['donor_name'] ?? '',
            'donor_code' => $au['donor_code'] ?? '',
            'donor_type' => $au['donor_type'] ?? '',
            'donation_type' => $au['donation_type'] ?? '',
            'collection_location' => $au['collection_location'] ?? '',
            'notes' => $au['unit_notes'] ?? '',
            'qr_data' => $au['qr_data'] ?? '',
        ]);
        if (($au['donor_type'] ?? '') === 'External Purchase') {
            $au['_donor_name'] = '';
            $au['_donor_age'] = '';
            $au['_donor_sex'] = '';
            $au['_donor_age_sex'] = '';
        } else {
            $au['_donor_name'] = (string)($au['donor_name'] ?? '');
            $dAge = calculate_age($au['donor_dob'] ?? null);
            $dSexFull = (string)($au['donor_gender'] ?? '');
            $dSex = $dSexFull !== '' ? substr($dSexFull, 0, 1) : '';
            $au['_donor_age'] = $dAge !== null ? (string)$dAge : '';
            $au['_donor_sex'] = in_array($dSexFull, ['Male', 'Female', 'Other'], true) ? $dSexFull : 'Male';
            $au['_donor_age_sex'] = ($dAge !== null ? $dAge . ' Y' : '') . ($dSex !== '' ? '/' . $dSex : '');
        }
    }
    unset($au);

    $patients = db_fetch_all(
        "SELECT p.id, p.patient_code, p.full_name, p.blood_group, p.contact_phone, p.age_years, p.gender,
                p.hospital_id, COALESCE(h.hospital_name, '') AS hospital_name,
                COALESCE(p.consultant_name, '') AS consultant_name, COALESCE(p.diagnosis, '') AS diagnosis,
                COALESCE((SELECT SUM(inv.balance_amount) FROM invoices inv WHERE inv.patient_id = p.id AND inv.is_deleted = 0 AND inv.status IN ('Unpaid','Partially Paid')), 0) AS due_balance,
                (SELECT COUNT(*) FROM blood_issues bi WHERE (bi.patient_id = p.id OR (p.full_name != '' AND bi.report_patient_name = p.full_name)) AND bi.status != 'Voided') AS tx_count,
                (SELECT CONCAT(
                    COALESCE((SELECT GROUP_CONCAT(DISTINCT bc.short_code SEPARATOR '/') FROM blood_issue_items bii INNER JOIN blood_components bc ON bc.id = bii.component_id WHERE bii.issue_id = bi.id), 'WB'),
                    '|',
                    IF(COALESCE(bi.transport_details, '') = 'Direct Replacement Bleed', 'Direct Bleed', 'Stock Issue'),
                    '|',
                    DATE_FORMAT(bi.issue_datetime, '%d/%m/%Y'),
                    '|',
                    COALESCE((SELECT ROUND(inv.total_amount, 0) FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 ORDER BY inv.id DESC LIMIT 1), 0),
                    '|',
                    COALESCE(NULLIF(bi.report_hospital_name, ''), NULLIF(h2.hospital_name, ''), '')
                )
                 FROM blood_issues bi
                 LEFT JOIN hospitals h2 ON h2.id = bi.hospital_id
                 WHERE (bi.patient_id = p.id OR (p.full_name != '' AND bi.report_patient_name = p.full_name))
                   AND bi.status != 'Voided'
                 ORDER BY bi.issue_datetime DESC, bi.id DESC LIMIT 1) AS last_tx,
                (SELECT CONCAT_WS(CHAR(31),
                    COALESCE(bi2.received_by, ''),
                    COALESCE(bi2.receiver_relation, ''),
                    COALESCE(bi2.receiver_id_no, ''),
                    COALESCE(bi2.hospital_id, 0),
                    COALESCE(NULLIF(bi2.report_hospital_name, ''), NULLIF(h2.hospital_name, ''), '')
                )
                 FROM blood_issues bi2
                 LEFT JOIN hospitals h2 ON h2.id = bi2.hospital_id
                 WHERE (bi2.patient_id = p.id OR (p.full_name != '' AND bi2.report_patient_name = p.full_name))
                   AND bi2.status != 'Voided'
                 ORDER BY bi2.issue_datetime DESC, bi2.id DESC LIMIT 1) AS last_recv
         FROM patients p
         LEFT JOIN hospitals h ON h.id = p.hospital_id
         WHERE p.is_deleted = 0 AND COALESCE(p.diagnosis, '') != 'Hospital Account'
         ORDER BY p.id DESC LIMIT 500"
    );
    $hospitals = db_fetch_all(
        "SELECT h.id, h.hospital_code, h.hospital_name, h.contact_phone,
                COALESCE((SELECT SUM(inv.balance_amount) FROM invoices inv WHERE inv.hospital_id = h.id AND inv.is_deleted = 0 AND inv.status IN ('Unpaid','Partially Paid')), 0) AS due_balance
         FROM hospitals h
         WHERE h.is_deleted = 0 AND h.status = 'Active'
         ORDER BY h.hospital_name ASC"
    );
    bbms_ensure_issue_share_columns();
    $recentIssues = db_fetch_all(
        "SELECT bi.id, bi.issue_code, bi.voucher_number, bi.issue_datetime, bi.received_by,
                bi.ref_by, bi.share_amount, bi.share_paid,
                COALESCE(NULLIF(bi.report_patient_name, ''), p.full_name) AS patient_name,
                COALESCE(NULLIF(bi.report_hospital_name, ''), h.hospital_name) AS hospital_name,
                (SELECT COUNT(*) FROM blood_issue_items bii WHERE bii.issue_id = bi.id) AS qty,
                (SELECT total_amount FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 LIMIT 1) AS total_amount,
                (SELECT balance_amount FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 LIMIT 1) AS balance_amount
         FROM blood_issues bi
         INNER JOIN patients p ON p.id = bi.patient_id
         INNER JOIN hospitals h ON h.id = bi.hospital_id
         WHERE bi.status != 'Voided'
         ORDER BY bi.id DESC LIMIT 10"
    );

    return [
        'availableUnits' => $availableUnits,
        'patients' => $patients,
        'hospitals' => $hospitals,
        'recentIssues' => $recentIssues,
    ];
}

/**
 * Compute invoice subtotal, discount, net total, paid, and due balance cleanly.
 * Supports Bill Total before Discount (gross bill entered in custom_total_amount minus discount_amount)
 * while preserving backwards compatibility when custom_total_amount overrides subtotal directly.
 */
function bbms_compute_issue_billing(float $subtotal, array $post, string $paymentMethod, float $paidAmount): array
{
    $discount = max(0.0, round((float)($post['discount_amount'] ?? 0), 2));
    $customTotalRaw = trim((string)($post['custom_total_amount'] ?? ''));
    $grossTotal = ($customTotalRaw !== '' && is_numeric($customTotalRaw)) ? max(0.0, round((float)$customTotalRaw, 2)) : round($subtotal, 2);

    if ($discount > 0.0) {
        $invSubtotal = $grossTotal;
        $invDiscount = min($grossTotal, $discount);
        $netTotal = max(0.0, round($grossTotal - $invDiscount, 2));
    } else {
        $netTotal = $grossTotal;
        $invSubtotal = ($netTotal > $subtotal) ? $netTotal : round($subtotal, 2);
        $invDiscount = ($netTotal < $invSubtotal) ? round($invSubtotal - $netTotal, 2) : 0.0;
    }

    $isDueMode = (stripos($paymentMethod, 'Due') !== false);
    $actualPaid = $isDueMode ? 0.0 : min($netTotal, max(0.0, round($paidAmount, 2)));
    $balance = max(0.0, round($netTotal - $actualPaid, 2));
    $invStatus = $balance <= 0.009 ? 'Paid' : ($actualPaid > 0 ? 'Partially Paid' : 'Unpaid');

    return [
        'inv_subtotal' => $invSubtotal,
        'inv_discount' => $invDiscount,
        'net_total' => $netTotal,
        'is_due' => $isDueMode,
        'actual_paid' => $actualPaid,
        'balance' => $balance,
        'status' => $invStatus,
    ];
}

function bbms_execute_quick_issue(array $post, int $uid, array $bloodGroups): array
{
    bbms_ensure_issue_donor_overrides_table();
    bbms_ensure_receiver_relation_column();
    bbms_ensure_issue_share_columns();

    $patientMode = $post['patient_mode'] ?? 'new'; // new | existing | bulk_sale
    $linkedReqId = max(0, (int)($post['linked_request_id'] ?? 0));
    $existingPartyRaw = trim((string)($post['existing_patient_id'] ?? ''));
    $unitIds = array_unique(array_filter(array_map('intval', $post['unit_ids'] ?? [])));
    $discount = max(0, (float)($post['discount_amount'] ?? 0));
    $paidAmount = max(0, (float)($post['paid_amount'] ?? 0));
    $paymentMethod = trim((string)($post['payment_method'] ?? 'Cash'));
    $hospitalSel = trim((string)($post['hospital_id'] ?? '0'));
    $customHospitalName = trim((string)($post['custom_hospital_name'] ?? ''));
    $crossmatchMode = (($post['crossmatch_mode'] ?? 'compatible') === 'without') ? 'without' : 'compatible';
    $doctorName = trim((string)($post['doctor_name'] ?? 'Attending Physician'));
    $notes = trim((string)($post['notes'] ?? ''));

    if (empty($unitIds)) {
        throw new RuntimeException('Please select at least one available blood bag to issue/sell.');
    }

    db_begin();
    try {
        $hospitalId = bbms_resolve_direct_donor_hospital($post);

        $unitRateOv = is_array($post['unit_rate_override'] ?? null) ? $post['unit_rate_override'] : [];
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
            if (isset($unitRateOv[$unitId]) && $unitRateOv[$unitId] !== '' && is_numeric($unitRateOv[$unitId])) {
                $price = max(0.0, round((float)$unitRateOv[$unitId], 2));
            }
            $u['_sale_price'] = $price;
            $subtotal += $price;
            $selectedUnits[] = $u;
        }

        $firstBg = $selectedUnits[0]['confirmed_blood_group'] ?: $selectedUnits[0]['initial_blood_group'];
        $firstCompId = (int)$selectedUnits[0]['component_id'];

        $linkedReqRow = null;
        if ($linkedReqId > 0) {
            $linkedReqRow = db_fetch_one(
                "SELECT * FROM blood_requests WHERE id = ? AND is_deleted = 0 FOR UPDATE",
                [$linkedReqId],
                'i'
            );
            if ($linkedReqRow && in_array($linkedReqRow['status'], ['Fulfilled', 'Cancelled', 'Rejected'], true)) {
                $linkedReqRow = null;
            }
        }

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
                $receiverName = trim((string)($post['received_by'] ?? '')) ?: $patientName;
            } else {
                $existingPatientId = str_starts_with($existingPartyRaw, 'P:')
                    ? (int)substr($existingPartyRaw, 2)
                    : (int)$existingPartyRaw;
                $pat = db_fetch_one("SELECT * FROM patients WHERE id = ? AND is_deleted = 0", [$existingPatientId], 'i');
                if (!$pat) {
                    throw new RuntimeException('Please select a valid Regular Party / Existing Patient.');
                }
                $patientId = (int)$pat['id'];
                $editedName = trim((string)($post['new_patient_name'] ?? ''));
                $editedAgeRaw = trim((string)($post['new_patient_age'] ?? ''));
                $editedGender = trim((string)($post['new_patient_gender'] ?? ''));
                $editedBg = trim((string)($post['new_patient_blood_group'] ?? ''));
                $editedDiag = trim((string)($post['new_diagnosis'] ?? ''));
                $editedPhone = trim((string)($post['receiver_phone'] ?? ''));

                $patientName = $editedName !== '' ? $editedName : (string)$pat['full_name'];
                $patientAge = $editedAgeRaw !== '' ? max(0, min(120, (int)$editedAgeRaw)) : (int)($pat['age_years'] ?? 0);
                $patientGender = in_array($editedGender, ['Male', 'Female', 'Other'], true) ? $editedGender : (string)($pat['gender'] ?? 'Male');
                $patientBg = (in_array($editedBg, $bloodGroups, true) || $editedBg === 'FFP')
                    ? $editedBg
                    : ((string)$pat['blood_group'] ?: $firstBg);
                $diagnosis = $editedDiag !== '' ? $editedDiag : (string)($pat['diagnosis'] ?? '');
                $updDoctor = $doctorName !== '' ? $doctorName : (string)($pat['consultant_name'] ?? '');
                if ((!array_key_exists('hospital_id', $post) || trim((string)($post['hospital_id'] ?? '')) === '') && $customHospitalName === '' && (int)($pat['hospital_id'] ?? 0) > 0) {
                    $hospitalId = (int)$pat['hospital_id'];
                }

                db_exec(
                    "UPDATE patients
                     SET full_name = ?, gender = ?, age_years = ?, hospital_id = ?, consultant_name = ?, blood_group = ?, diagnosis = ?, contact_phone = IF(? != '' AND (contact_phone IS NULL OR contact_phone = ''), ?, contact_phone)
                     WHERE id = ?",
                    [$patientName, $patientGender, $patientAge, $hospitalId, $updDoctor, $patientBg, $diagnosis, $editedPhone, $editedPhone, $patientId],
                    'ssiisssssi'
                );
                $receiverName = trim((string)($post['received_by'] ?? '')) ?: $patientName;
            }
        } else {
            $patientName = trim((string)($post['new_patient_name'] ?? ''));
            $patientPhone = trim((string)($post['new_patient_phone'] ?? $post['receiver_phone'] ?? ''));
            $isBulkSale = ($patientMode === 'bulk_sale');
            $patientGender = $isBulkSale ? 'Other' : trim((string)($post['new_patient_gender'] ?? 'Male'));
            $patientAge = $isBulkSale ? 0 : max(0, min(120, (int)($post['new_patient_age'] ?? 30)));
            $patientBg = $isBulkSale ? $firstBg : (trim((string)($post['new_patient_blood_group'] ?? '')) ?: $firstBg);
            $diagnosis = $isBulkSale ? 'Direct / Bulk Blood Sale' : trim((string)($post['new_diagnosis'] ?? 'Blood Transfusion'));
            if ($isBulkSale) {
                $doctorName = 'Direct / Bulk Sale';
            }
            $receiverName = trim((string)($post['received_by'] ?? '')) ?: $patientName;

            if ($patientName === '') {
                throw new RuntimeException('Please enter Patient / Buyer Name.');
            }
            if (!in_array($patientBg, $bloodGroups, true) && $patientBg !== 'FFP') {
                $patientBg = $firstBg;
            }

            if ($linkedReqRow && !$isBulkSale && (int)$linkedReqRow['patient_id'] > 0) {
                $patientId = (int)$linkedReqRow['patient_id'];
                db_exec(
                    "UPDATE patients SET full_name = ?, gender = ?, age_years = ?, hospital_id = ?, consultant_name = ?, blood_group = ?, diagnosis = ?, contact_phone = IF(? != '', ?, contact_phone) WHERE id = ?",
                    [$patientName, $patientGender, $patientAge, $hospitalId, $doctorName, $patientBg, $diagnosis, $patientPhone, $patientPhone, $patientId],
                    'ssiisssssi'
                );
            } else {
                $linkKhata = !empty($post['link_existing_khata']);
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
                    audit_log('PATIENT_CREATED', 'patients', $patientId, $patCode, null, [
                        'name' => $patientName,
                        'blood_group' => $patientBg,
                        'gender' => $patientGender,
                        'age' => $patientAge,
                        'phone' => $patientPhone,
                    ]);
                }
            }
        }

        $patientAge = isset($patientAge) ? $patientAge : 0;
        $patientGender = isset($patientGender) ? $patientGender : 'Male';
        $repAgeSexStr = ($patientAge > 0) ? ($patientAge . ' Y / ' . $patientGender) : $patientGender;
        $bpCtx = bbms_resolve_bill_party_context($post, $hospitalId, $patientName, $repAgeSexStr, $patientBg, $uid);
        if (!empty($bpCtx['has_bill_party'])) {
            $hospitalId = (int)$bpCtx['bill_hospital_id'];
            $patientId = (int)$bpCtx['bill_patient_id'];
            $notes = trim($notes . ($notes !== '' ? ' | ' : '') . $bpCtx['khata_ref_note']);
        }

        $qty = count($selectedUnits);
        $xmLabel = $crossmatchMode === 'without' ? 'Without Cross Match' : 'Cross Match Compatible';
        if ($linkedReqRow) {
            $reqId = (int)$linkedReqRow['id'];
            $reqCode = (string)$linkedReqRow['request_code'];
            $newFulfilled = (int)$linkedReqRow['units_fulfilled'] + $qty;
            $newReqStatus = ($newFulfilled >= (int)$linkedReqRow['units_requested']) ? 'Fulfilled' : 'Partially Fulfilled';
            db_exec(
                "UPDATE blood_requests
                 SET hospital_id = ?, blood_group = ?, units_fulfilled = ?, doctor_name = ?, special_requirements = ?, approval_status = 'Approved', status = ?, approved_by = COALESCE(approved_by, ?), approved_at = COALESCE(approved_at, NOW()), remarks = IF(? != '', ?, remarks)
                 WHERE id = ?",
                [$hospitalId, $patientBg, $newFulfilled, $doctorName, $xmLabel, $newReqStatus, $uid, $notes, $notes, $reqId],
                'isisssissi'
            );
            db_exec(
                "UPDATE blood_request_items SET status = ? WHERE request_id = ?",
                [$newReqStatus, $reqId],
                'si'
            );
        } else {
            $reqCode = next_document_number('request');
            $reqId = db_insert(
                "INSERT INTO blood_requests (request_code, request_datetime, hospital_id, patient_id, blood_group, component_id, units_requested, units_fulfilled, required_datetime, priority, doctor_name, clinical_indication, special_requirements, requested_by_name, approval_status, status, approved_by, approved_at, remarks, created_by)
                 VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, NOW(), 'Routine', ?, ?, ?, ?, 'Approved', 'Fulfilled', ?, NOW(), ?, ?)",
                [$reqCode, $hospitalId, $patientId, $patientBg, $firstCompId, $qty, $qty, $doctorName, ($patientMode === 'bulk_sale' ? 'Direct Bulk Sale' : 'Direct Patient Issue'), $xmLabel, $receiverName, $uid, $notes, $uid]
            );
        }

        $issueCode = next_document_number('issue');
        $voucherNo = next_document_number('voucher');
        $receiverPhone = trim((string)($post['receiver_phone'] ?? ''));
        $receiverRelation = trim((string)($post['receiver_relation'] ?? ''));
        $refBy = trim((string)($post['ref_by'] ?? ''));
        $shareAmt = max(0.0, round((float)($post['share_amount'] ?? 0), 2));
        $issueId = db_insert(
            "INSERT INTO blood_issues (issue_code, voucher_number, request_id, patient_id, hospital_id, issue_datetime, issued_by, received_by, receiver_id_no, receiver_relation, transport_details, status, notes, ref_by, share_amount, share_paid)
             VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, 'Insulated Cold Box (2-6C)', 'Issued', ?, ?, ?, 0)",
            [$issueCode, $voucherNo, $reqId, $patientId, $hospitalId, $uid, $receiverName, ($receiverPhone !== '' ? $receiverPhone : null), ($receiverRelation !== '' ? $receiverRelation : null), $notes, $refBy, $shareAmt]
        );
        bbms_apply_bill_party_to_issue($issueId, $bpCtx);

        $xmHours = max(1, (int)setting('crossmatch_validity_hours', 72));
        $isBulkOrder = ($patientMode === 'bulk_sale') || ($patientMode === 'existing' && str_starts_with($existingPartyRaw, 'H:'));
        $donorNameOv = $post['donor_name_override'] ?? [];
        $donorAgeSexOv = $post['donor_age_sex_override'] ?? [];
        $donorAgeOv = $post['donor_age_override'] ?? [];
        $donorSexOv = $post['donor_sex_override'] ?? [];
        $donorBgOv = $post['donor_bg_override'] ?? [];
        $bagNoOv = $post['bag_no_override'] ?? [];
        $compOv = $post['component_override'] ?? [];
        $volMlOv = $post['volume_ml_override'] ?? [];

        if (!$isBulkOrder || !empty($bpCtx['has_bill_party'])) {
            $compatPatBg = !empty($bpCtx['has_bill_party']) ? (string)$bpCtx['report_patient_bg'] : $patientBg;
            foreach ($selectedUnits as $idxCompat => $uCompat) {
                $uidCompat = (int)$uCompat['id'];
                $ovBgCompat = trim((string)($donorBgOv[$uidCompat] ?? ''));
                $effCompatBg = ($ovBgCompat !== '' && (in_array($ovBgCompat, $bloodGroups, true) || $ovBgCompat === 'FFP'))
                    ? $ovBgCompat
                    : (string)($uCompat['confirmed_blood_group'] ?: $uCompat['initial_blood_group']);
                bbms_assert_blood_compatibility($compatPatBg, $effCompatBg, 'Unit #' . ($idxCompat + 1));
            }
        }

        foreach ($selectedUnits as &$u) {
            $uidKey = (int)$u['id'];
            $uBg = $u['confirmed_blood_group'] ?: $u['initial_blood_group'];

            $ovBg = trim((string)($donorBgOv[$uidKey] ?? ''));
            if ($ovBg !== '' && (in_array($ovBg, $bloodGroups, true) || $ovBg === 'FFP')) {
                $uBg = $ovBg;
                $u['confirmed_blood_group'] = $ovBg;
            }

            $ovBagNo = trim((string)($bagNoOv[$uidKey] ?? ''));
            $issuedUnitBarcode = ($ovBagNo !== '') ? $ovBagNo : (string)$u['barcode'];
            if ($ovBagNo !== '' && $ovBagNo !== bbms_display_bag_no($u['barcode'])) {
                $dupBag = db_fetch_val(
                    "SELECT id FROM blood_units WHERE (barcode = ? OR unit_code = ?) AND id != ? AND is_deleted = 0",
                    [$ovBagNo, $ovBagNo, $uidKey],
                    'ssi'
                );
                if ($dupBag) {
                    throw new RuntimeException("Bag Number '{$ovBagNo}' already exists in stock.");
                }
            }

            $ovName = trim((string)($donorNameOv[$uidKey] ?? ''));
            $ovAgeSex = trim((string)($donorAgeSexOv[$uidKey] ?? ''));
            $ovAge = trim((string)($donorAgeOv[$uidKey] ?? ''));
            $ovSex = trim((string)($donorSexOv[$uidKey] ?? ''));
            if ($ovAgeSex === '' && ($ovAge !== '' || $ovSex !== '')) {
                if ($ovAge !== '') {
                    $ovAgeSex = $ovAge . ' Y' . ($ovSex !== '' ? ' / ' . $ovSex : '');
                } elseif ($ovName !== '' && $ovSex !== '') {
                    $ovAgeSex = $ovSex;
                }
            }
            $ovCompRaw = trim((string)($compOv[$uidKey] ?? ''));
            $ovComp = in_array($ovCompRaw, ['F.W.B', 'PCV', 'FFP', 'PLT', 'Other'], true) ? $ovCompRaw : '';
            $ovVolRaw = trim((string)($volMlOv[$uidKey] ?? ''));
            $ovVol = ($ovVolRaw !== '' && is_numeric($ovVolRaw) && (int)$ovVolRaw > 0) ? (int)$ovVolRaw : null;

            bbms_save_issue_donor_override($issueId, $uidKey, [
                'donor_name' => $ovName,
                'donor_age_sex' => $ovAgeSex,
                'donor_blood_group' => $uBg,
                'bag_number' => $ovBagNo !== '' ? $ovBagNo : bbms_display_bag_no($u['barcode']),
                'component_label' => $ovComp,
                'volume_ml' => $ovVol,
            ]);

            $xmId = null;
            if ($crossmatchMode === 'compatible') {
                $xmCode = next_document_number('crossmatch');
                $validUntil = date('Y-m-d H:i:s', time() + ($xmHours * 3600));
                $xmId = db_insert(
                    "INSERT INTO crossmatch_records (crossmatch_code, request_id, patient_id, blood_unit_id, donor_blood_group, patient_blood_group, test_method, test_datetime, valid_until, technician_id, result, reviewer_id, approved_by, approved_at, is_valid, remarks)
                     VALUES (?, ?, ?, ?, ?, ?, 'Cross Match Compatible', NOW(), ?, ?, 'Compatible', ?, ?, NOW(), 1, 'Recorded during Quick Issue')",
                    [$xmCode, $reqId, $patientId, $uidKey, $uBg, $patientBg, $validUntil, $uid, $uid, $uid]
                );
            }

            db_insert(
                "INSERT INTO blood_issue_items (issue_id, blood_unit_id, crossmatch_id, component_id, blood_group, unit_barcode, quantity, expiry_date)
                 VALUES (?, ?, ?, ?, ?, ?, 1, ?)",
                [$issueId, $uidKey, $xmId, (int)$u['component_id'], $uBg, $issuedUnitBarcode, $u['expiry_date']]
            );
            db_exec("UPDATE blood_units SET inventory_status = 'Issued', is_reserved = 0, reserved_for_request_id = NULL WHERE id = ?", [$uidKey], 'i');
            record_inventory_movement([
                'blood_unit_id' => $uidKey,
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
        unset($u);

        $billCalc = bbms_compute_issue_billing($subtotal, $post, $paymentMethod, $paidAmount);
        $invSubtotal = $billCalc['inv_subtotal'];
        $invDiscount = $billCalc['inv_discount'];
        $netTotal = $billCalc['net_total'];
        $isDueMode = $billCalc['is_due'];
        $actualPaid = $billCalc['actual_paid'];
        $balance = $billCalc['balance'];
        $invStatus = $billCalc['status'];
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

        $consUsedList = bbms_deduct_consumables_for_issue($post['consumable_qty'] ?? [], "Quick Issue ({$issueCode}) for {$patientName}", $uid);

        audit_log('QUICK_ISSUE_COMPLETED', 'blood_issues', $issueId, $issueCode, null, ['units' => $qty, 'total' => $netTotal, 'paid' => $actualPaid, 'due' => $balance, 'crossmatch' => $xmLabel, 'consumables' => $consUsedList]);
        db_commit();
        return ['issue_id' => $issueId, 'issue_code' => $issueCode, 'qty' => $qty, 'xm_label' => $xmLabel, 'balance' => $balance, 'consumables' => $consUsedList];
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}


/**
 * Ensure daily_shift_handovers table exists for Zero-Cash Shift Start & Handover tracking.
 */
function bbms_daily_report_ensure(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    db()->query(
        "CREATE TABLE IF NOT EXISTS `daily_shift_handovers` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `shift_code` VARCHAR(32) NOT NULL,
          `shift_date` DATE NOT NULL,
          `started_at` DATETIME NOT NULL,
          `ended_at` DATETIME DEFAULT NULL,
          `started_by` INT UNSIGNED NOT NULL,
          `ended_by` INT UNSIGNED DEFAULT NULL,
          `staff_name` VARCHAR(120) NOT NULL,
          `dept_scope` VARCHAR(30) NOT NULL DEFAULT 'All',
          `shift_slot` VARCHAR(60) DEFAULT NULL,
          `attendance_status` VARCHAR(40) NOT NULL DEFAULT 'Present',
          `opening_cash` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
          `opening_stock_json` TEXT DEFAULT NULL,
          `cash_in_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
          `bank_in_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
          `receivable_due_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
          `cash_out_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
          `payable_due_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
          `closing_cash` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
          `closing_stock_json` TEXT DEFAULT NULL,
          `handover_to` VARCHAR(120) DEFAULT NULL,
          `notes` TEXT DEFAULT NULL,
          `status` ENUM('Open','Closed') NOT NULL DEFAULT 'Open',
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_shift_date` (`shift_date`, `status`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $cols = array_column(db_fetch_all("SHOW COLUMNS FROM `daily_shift_handovers`"), 'Field');
    if (!in_array('shift_slot', $cols, true)) {
        db()->query("ALTER TABLE `daily_shift_handovers` ADD COLUMN `shift_slot` VARCHAR(60) DEFAULT NULL AFTER `staff_name`");
    }
    if (!in_array('attendance_status', $cols, true)) {
        db()->query("ALTER TABLE `daily_shift_handovers` ADD COLUMN `attendance_status` VARCHAR(40) NOT NULL DEFAULT 'Present' AFTER `shift_slot`");
    }
    if (!in_array('dept_scope', $cols, true)) {
        db()->query("ALTER TABLE `daily_shift_handovers` ADD COLUMN `dept_scope` VARCHAR(30) NOT NULL DEFAULT 'All' AFTER `staff_name`");
    }

    db()->query(
        "CREATE TABLE IF NOT EXISTS `owner_cash_handovers` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `handover_code` VARCHAR(32) NOT NULL,
          `handover_date` DATE NOT NULL,
          `handover_datetime` DATETIME NOT NULL,
          `shift_id` INT UNSIGNED DEFAULT NULL,
          `from_user_id` INT UNSIGNED DEFAULT NULL,
          `from_staff_name` VARCHAR(120) NOT NULL,
          `to_recipient` VARCHAR(120) NOT NULL DEFAULT 'Doctor Sahib (Owner)',
          `amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
          `payment_mode` VARCHAR(40) NOT NULL DEFAULT 'Cash',
          `notes` VARCHAR(255) DEFAULT NULL,
          `status` ENUM('Deposited','Voided') NOT NULL DEFAULT 'Deposited',
          `verified_by` INT UNSIGNED DEFAULT NULL,
          `verified_by_name` VARCHAR(120) DEFAULT NULL,
          `verified_at` DATETIME DEFAULT NULL,
          `created_by` INT UNSIGNED DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_owner_cash_date` (`handover_date`, `status`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ochCols = array_column(db_fetch_all("SHOW COLUMNS FROM `owner_cash_handovers`"), 'Field');
    if (!in_array('verified_by', $ochCols, true)) {
        db()->query("ALTER TABLE `owner_cash_handovers` ADD COLUMN `verified_by` INT UNSIGNED DEFAULT NULL AFTER `status`");
    }
    if (!in_array('verified_by_name', $ochCols, true)) {
        db()->query("ALTER TABLE `owner_cash_handovers` ADD COLUMN `verified_by_name` VARCHAR(120) DEFAULT NULL AFTER `verified_by`");
    }
    if (!in_array('verified_at', $ochCols, true)) {
        db()->query("ALTER TABLE `owner_cash_handovers` ADD COLUMN `verified_at` DATETIME DEFAULT NULL AFTER `verified_by_name`");
    }
}

/**
 * Admin-configurable shift timings (stored in system_settings.shift_schedules_json).
 */
function bbms_get_shift_schedules(): array
{
    $defaults = [
        'morning' => ['key' => 'morning', 'label' => 'Morning Shift', 'start' => '08:00', 'end' => '20:00'],
        'night'   => ['key' => 'night',   'label' => 'Night Shift',   'start' => '20:00', 'end' => '08:00'],
    ];
    $raw = db_fetch_val("SELECT setting_value FROM system_settings WHERE setting_key = 'shift_schedules_json' LIMIT 1");
    if ($raw) {
        $parsed = json_decode((string)$raw, true);
        if (is_array($parsed)) {
            foreach ($defaults as $k => $def) {
                if (!empty($parsed[$k]) && is_array($parsed[$k])) {
                    $defaults[$k]['label'] = trim((string)($parsed[$k]['label'] ?? $def['label'])) ?: $def['label'];
                    $defaults[$k]['start'] = preg_match('/^\d{2}:\d{2}$/', (string)($parsed[$k]['start'] ?? '')) ? $parsed[$k]['start'] : $def['start'];
                    $defaults[$k]['end'] = preg_match('/^\d{2}:\d{2}$/', (string)($parsed[$k]['end'] ?? '')) ? $parsed[$k]['end'] : $def['end'];
                }
            }
        }
    }
    return $defaults;
}

function bbms_save_shift_schedules(array $schedules): void
{
    $clean = [];
    $defaults = bbms_get_shift_schedules();
    foreach ($defaults as $k => $def) {
        $row = $schedules[$k] ?? [];
        $clean[$k] = [
            'key' => $k,
            'label' => trim((string)($row['label'] ?? $def['label'])) ?: $def['label'],
            'start' => preg_match('/^\d{2}:\d{2}$/', (string)($row['start'] ?? '')) ? $row['start'] : $def['start'],
            'end' => preg_match('/^\d{2}:\d{2}$/', (string)($row['end'] ?? '')) ? $row['end'] : $def['end'],
        ];
    }
    $json = json_encode($clean);
    $exists = db_fetch_val("SELECT id FROM system_settings WHERE setting_key = 'shift_schedules_json' LIMIT 1");
    if ($exists) {
        db_exec("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'shift_schedules_json'", [$json], 's');
    } else {
        db_exec(
            "INSERT INTO system_settings (setting_group, setting_key, setting_value, value_type, label, description)
             VALUES ('general', 'shift_schedules_json', ?, 'json', 'Shift Timings', 'Admin-configured duty shift start/end timings')",
            [$json]
        );
    }
    load_settings(true);
}

function bbms_detect_shift_slot(?string $nowHi = null): string
{
    $nowHi = $nowHi ?: date('H:i');
    $parts = explode(':', $nowHi);
    $nowMin = ((int)$parts[0] * 60) + (int)($parts[1] ?? 0);
    foreach (bbms_get_shift_schedules() as $k => $sh) {
        [$shH, $shM] = array_map('intval', explode(':', $sh['start']));
        [$ehH, $ehM] = array_map('intval', explode(':', $sh['end']));
        $sMin = $shH * 60 + $shM;
        $eMin = $ehH * 60 + $ehM;
        if ($sMin < $eMin) {
            if ($nowMin >= $sMin && $nowMin < $eMin) return $k;
        } else {
            if ($nowMin >= $sMin || $nowMin < $eMin) return $k;
        }
    }
    return 'morning';
}

function bbms_compute_attendance_status(string $slotKey): array
{
    $schedules = bbms_get_shift_schedules();
    $sh = $schedules[$slotKey] ?? reset($schedules);
    $slotLabel = $sh['label'] . ' (' . $sh['start'] . ' - ' . $sh['end'] . ')';
    $nowMin = ((int)date('H') * 60) + (int)date('i');
    [$shH, $shM] = array_map('intval', explode(':', $sh['start']));
    $startMin = $shH * 60 + $shM;
    $diff = $nowMin - $startMin;
    // Allow overnight tolerance: only treat positive lag within 4 hours as Late
    $att = ($diff > 15 && $diff < 240) ? ('Present (Late ' . $diff . 'm)') : 'Present (On Time)';
    return ['slot_label' => $slotLabel, 'attendance' => $att];
}

/**
 * Current live blood stock snapshot keyed by blood group + FFP + totals.
 */
function bbms_get_current_stock_snapshot(): array
{
    $groups = get_blood_groups();
    $snapshot = [
        'groups' => array_fill_keys($groups, 0),
        'ffp' => 0,
        'separation_only' => 0,
        'reserved' => 0,
        'pending' => bbms_get_pending_stock_count(),
        'total_ready' => 0,
    ];

    $rows = db_fetch_all(
        "SELECT COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) AS bg,
                bc.code AS comp_code,
                bu.inventory_status,
                CASE WHEN COALESCE(don.donation_type, '') = 'Separation Only'
                          OR bu.notes LIKE 'Separation Only (%'
                     THEN 1 ELSE 0 END AS is_sep,
                COUNT(*) AS cnt
         FROM blood_units bu
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         LEFT JOIN donations don ON don.id = bu.donation_id
         WHERE bu.is_deleted = 0
           AND bu.expiry_date >= CURDATE()
           AND bu.inventory_status IN ('Available', 'Reserved')
         GROUP BY COALESCE(bu.confirmed_blood_group, bu.initial_blood_group), bc.code, bu.inventory_status, is_sep"
    );

    foreach ($rows as $r) {
        $cnt = (int)$r['cnt'];
        if ($r['inventory_status'] === 'Reserved') {
            $snapshot['reserved'] += $cnt;
            continue;
        }
        $snapshot['total_ready'] += $cnt;
        if ((int)$r['is_sep'] === 1) {
            $snapshot['separation_only'] += $cnt;
        }
        if ($r['comp_code'] === 'FFP' || $r['bg'] === 'FFP') {
            $snapshot['ffp'] += $cnt;
        } elseif (isset($snapshot['groups'][$r['bg']])) {
            $snapshot['groups'][$r['bg']] += $cnt;
        }
    }

    return $snapshot;
}

function bbms_detect_user_dept_scope(): string
{
    if (!function_exists('current_user') || !current_user()) {
        return 'All';
    }
    if (function_exists('is_admin') && is_admin()) {
        return 'All';
    }
    $hasLab = function_exists('has_perm') && has_perm('laboratory.view');
    $hasBlood = function_exists('has_any_perm') && has_any_perm(['issues.view', 'inventory.view', 'donations.create']);
    if ($hasLab && !$hasBlood) {
        return 'Lab';
    }
    if ($hasBlood && !$hasLab) {
        return 'Blood Bank';
    }
    return 'All';
}

/**
 * Fetch the currently open shift (if any), preferring current user's own open shift or matching dept scope.
 */
function bbms_get_open_shift(?int $preferUserId = null): ?array
{
    bbms_daily_report_ensure();
    $uid = $preferUserId ?? (function_exists('current_user') && current_user() ? (int)(current_user()['id'] ?? 0) : 0);
    if ($uid > 0) {
        $own = db_fetch_one("SELECT * FROM daily_shift_handovers WHERE status = 'Open' AND started_by = ? ORDER BY id DESC LIMIT 1", [$uid], 'i');
        if ($own) {
            return $own;
        }
    }
    $scope = bbms_detect_user_dept_scope();
    if ($scope !== 'All') {
        $scoped = db_fetch_one(
            "SELECT * FROM daily_shift_handovers WHERE status = 'Open' AND (dept_scope = ? OR dept_scope = 'All') ORDER BY (dept_scope = ?) DESC, id DESC LIMIT 1",
            [$scope, $scope],
            'ss'
        );
        if ($scoped) {
            return $scoped;
        }
        return null;
    }
    $row = db_fetch_one("SELECT * FROM daily_shift_handovers WHERE status = 'Open' ORDER BY id DESC LIMIT 1");
    return $row ?: null;
}

/**
 * Start a new duty shift starting at Zero Cash (or specified float) and snapshotting current stock.
 * Allows concurrent Lab-only and Blood-Bank-only Day shifts when different operators work separately.
 */
function bbms_start_daily_shift(int $uid, string $staffName, float $openingCash = 0.0, string $notes = '', string $shiftSlotKey = '', ?string $deptScope = null): int
{
    bbms_daily_report_ensure();
    $scope = $deptScope ?: bbms_detect_user_dept_scope();
    if (!in_array($scope, ['All', 'Blood Bank', 'Lab'], true)) {
        $scope = 'All';
    }

    $openRows = db_fetch_all("SELECT * FROM daily_shift_handovers WHERE status = 'Open' ORDER BY id DESC");
    foreach ($openRows as $or) {
        $orScope = (string)($or['dept_scope'] ?? 'All');
        if ((int)$or['started_by'] === $uid) {
            throw new RuntimeException('You already have an active shift (' . $or['shift_code'] . ') open. Please close & handover it first.');
        }
        if ($scope === 'All' || $orScope === 'All' || $orScope === $scope) {
            throw new RuntimeException('An active ' . ($orScope === 'All' ? '' : ($orScope . ' ')) . 'shift (' . $or['shift_code'] . ' — ' . $or['staff_name'] . ') is already open. Please close & handover it before starting a new ' . $scope . ' shift.');
        }
    }

    $slotKey = $shiftSlotKey !== '' ? $shiftSlotKey : bbms_detect_shift_slot();
    $attInfo = bbms_compute_attendance_status($slotKey);

    $today = date('Y-m-d');
    $seq = (int)db_fetch_val("SELECT COUNT(*) FROM daily_shift_handovers WHERE shift_date = ?", [$today]) + 1;
    $shiftCode = 'SHF-' . date('Ymd') . '-' . str_pad((string)$seq, 2, '0', STR_PAD_LEFT);
    $stockSnap = json_encode(bbms_get_current_stock_snapshot());

    $id = db_insert(
        "INSERT INTO daily_shift_handovers (shift_code, shift_date, started_at, started_by, staff_name, dept_scope, shift_slot, attendance_status, opening_cash, opening_stock_json, notes, status)
         VALUES (?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, 'Open')",
        [$shiftCode, $today, $uid, trim($staffName) !== '' ? trim($staffName) : 'Counter Staff', $scope, $attInfo['slot_label'], $attInfo['attendance'], max(0.0, round($openingCash, 2)), $stockSnap, trim($notes)]
    );
    audit_log('SHIFT_STARTED', 'reports', $id, $shiftCode, null, ['opening_cash' => $openingCash, 'slot' => $attInfo['slot_label'], 'attendance' => $attInfo['attendance'], 'dept_scope' => $scope]);
    return $id;
}

/**
 * Close an active duty shift and store calculated cash, payables, receivables, and closing stock snapshot.
 */
function bbms_close_daily_shift(int $shiftId, int $uid, string $handoverTo = '', string $notes = ''): array
{
    bbms_daily_report_ensure();
    $shift = db_fetch_one("SELECT * FROM daily_shift_handovers WHERE id = ? AND status = 'Open'", [$shiftId], 'i');
    if (!$shift) {
        throw new RuntimeException('Open shift record not found.');
    }

    $now = date('Y-m-d H:i:s');
    $deptScope = (string)($shift['dept_scope'] ?? 'All');
    $summary = bbms_get_daily_working_summary($shift['shift_date'], null, $shift['started_at'], $now, (float)$shift['opening_cash']);
    $labSummary = function_exists('bbms_lab_get_summary')
        ? bbms_lab_get_summary($shift['shift_date'], $shift['started_at'], $now, $shiftId)
        : ['totals' => ['cash_received' => 0.0, 'online_received' => 0.0, 'total_lenay_hain' => 0.0, 'total_denay_hain' => 0.0, 'expense_paid' => 0.0, 'share_paid' => 0.0, 'dr_share_paid' => 0.0, 'final_amount' => 0.0]];
    $lt = $labSummary['totals'];

    if ($deptScope === 'Lab') {
        $cashIn = round((float)$lt['cash_received'], 2);
        $bankIn = round((float)$lt['online_received'], 2);
        $recDue = round((float)$lt['total_lenay_hain'], 2);
        $cashOut = round((float)$lt['expense_paid'] + (float)$lt['share_paid'] + (float)$lt['dr_share_paid'], 2);
        $payDue = round((float)$lt['total_denay_hain'], 2);
        $closingCash = round((float)$shift['opening_cash'] + (float)$lt['final_amount'], 2);
    } elseif ($deptScope === 'Blood Bank') {
        $cashIn = (float)$summary['totals']['cash_in'];
        $bankIn = (float)$summary['totals']['bank_in'];
        $recDue = (float)$summary['totals']['receivable_due'];
        $cashOut = (float)$summary['totals']['cash_out'];
        $payDue = (float)$summary['totals']['payable_due'];
        $closingCash = (float)$summary['totals']['net_cash_hand'];
    } else {
        $cashIn = round((float)$summary['totals']['cash_in'] + (float)$lt['cash_received'], 2);
        $bankIn = round((float)$summary['totals']['bank_in'] + (float)$lt['online_received'], 2);
        $recDue = round((float)$summary['totals']['receivable_due'] + (float)$lt['total_lenay_hain'], 2);
        $cashOut = round((float)$summary['totals']['cash_out'] + (float)$lt['expense_paid'] + (float)$lt['share_paid'] + (float)$lt['dr_share_paid'], 2);
        $payDue = round((float)$summary['totals']['payable_due'] + (float)$lt['total_denay_hain'], 2);
        $closingCash = round((float)$summary['totals']['net_cash_hand'] + (float)$lt['final_amount'], 2);
    }

    $closingSnap = json_encode(bbms_get_current_stock_snapshot());
    $mergedNotes = trim($shift['notes'] . ($notes !== '' ? ($shift['notes'] !== '' ? ' | ' : '') . $notes : ''));

    db_exec(
        "UPDATE daily_shift_handovers
         SET ended_at = ?, ended_by = ?, cash_in_total = ?, bank_in_total = ?, receivable_due_total = ?,
             cash_out_total = ?, payable_due_total = ?, closing_cash = ?, closing_stock_json = ?,
             handover_to = ?, notes = ?, status = 'Closed'
         WHERE id = ?",
        [
            $now,
            $uid,
            $cashIn,
            $bankIn,
            $recDue,
            $cashOut,
            $payDue,
            $closingCash,
            $closingSnap,
            trim($handoverTo),
            $mergedNotes,
            $shiftId,
        ],
        'siddddddsssi'
    );
    audit_log('SHIFT_HANDOVER_CLOSED', 'reports', $shiftId, $shift['shift_code'], null, [
        'closing_cash' => $closingCash,
        'handover_to' => $handoverTo,
        'dept_scope' => $deptScope,
    ]);

    return db_fetch_one("SELECT * FROM daily_shift_handovers WHERE id = ?", [$shiftId], 'i') ?: $shift;
}

/**
 * Parse optional per-bag rate suffix ("@ 1500") stored in blood_units.notes during Bulk Stock Purchase.
 */
function bbms_extract_unit_rate_from_notes(?string $notes): ?float
{
    if ($notes !== null && preg_match('/@\s*([0-9]+(?:\.[0-9]+)?)/', $notes, $m)) {
        return round((float)$m[1], 2);
    }
    return null;
}

/**
 * Find all External Purchase blood_units associated with a Blood Bags Purchase expense row.
 */
function bbms_find_units_for_purchase_expense(array $ex): array
{
    if (!in_array((string)($ex['category'] ?? ''), ['Blood Bags Purchase', 'Blood Stock Purchase'], true)) {
        return [];
    }
    $vendor = trim(preg_replace('/\s+/', ' ', (string)($ex['vendor_name'] ?? '')));
    if ($vendor === '') {
        return [];
    }
    $desc = (string)($ex['description'] ?? '');
    $barcodes = [];
    if (preg_match('/Purchased\s+\d+\s+blood bag\(s\):\s*(.+)$/i', $desc, $bm)) {
        $rawList = preg_replace('/\s*\[(Settled|Bulk Settled|Payment|Adjusted|Switched).*$/i', '', $bm[1]);
        foreach (explode(',', $rawList) as $part) {
            $tok = trim(preg_replace('/\s*\([^)]*\).*$/', '', trim($part)));
            if ($tok !== '') {
                $barcodes[] = $tok;
            }
        }
    }
    $barcodes = array_values(array_unique($barcodes));
    $matched = [];
    if (!empty($barcodes)) {
        $ph = implode(',', array_fill(0, count($barcodes), '?'));
        $matched = db_fetch_all(
            "SELECT bu.id, bu.barcode, bu.unit_code, bu.notes, bu.inventory_status, bu.created_at,
                    CASE WHEN COALESCE(bu.notes, '') LIKE 'Pending Stock%'
                              OR EXISTS (SELECT 1 FROM inventory_movements im WHERE im.blood_unit_id = bu.id AND im.to_status = 'Testing Pending')
                         THEN 1 ELSE 0 END AS was_pending
             FROM blood_units bu
             INNER JOIN donors d ON d.id = bu.donor_id
             WHERE bu.is_deleted = 0 AND d.donor_type = 'External Purchase'
               AND LOWER(TRIM(d.full_name)) = LOWER(?)
               AND (bu.barcode IN ({$ph}) OR bu.unit_code IN ({$ph}))",
            array_merge([$vendor], $barcodes, $barcodes)
        );
    }
    if (empty($matched) && !empty($ex['created_at'])) {
        $matched = db_fetch_all(
            "SELECT bu.id, bu.barcode, bu.unit_code, bu.notes, bu.inventory_status, bu.created_at,
                    CASE WHEN COALESCE(bu.notes, '') LIKE 'Pending Stock%'
                              OR EXISTS (SELECT 1 FROM inventory_movements im WHERE im.blood_unit_id = bu.id AND im.to_status = 'Testing Pending')
                         THEN 1 ELSE 0 END AS was_pending
             FROM blood_units bu
             INNER JOIN donors d ON d.id = bu.donor_id
             WHERE bu.is_deleted = 0 AND d.donor_type = 'External Purchase'
               AND LOWER(TRIM(d.full_name)) = LOWER(?)
               AND ABS(TIMESTAMPDIFF(SECOND, bu.created_at, ?)) <= 30",
            [$vendor, (string)$ex['created_at']]
        );
    }
    return $matched;
}

/**
 * Find the Blood Bags Purchase expense row associated with a purchased blood unit (exact barcode or 30s batch timestamp).
 */
function bbms_find_purchase_expense_for_unit(array $unit): ?array
{
    if (($unit['donor_type'] ?? '') !== 'External Purchase') {
        return null;
    }
    $supplier = trim(preg_replace('/\s+/', ' ', (string)($unit['source_name'] ?? ($unit['supplier_name'] ?? ''))));
    if ($supplier === '') {
        return null;
    }
    $barcode = trim((string)($unit['barcode'] ?? ''));
    if ($barcode !== '' && !str_starts_with($barcode, 'NOBAG-')) {
        $byBag = db_fetch_one(
            "SELECT ex.*, COALESCE(u.full_name, 'Staff') AS staff_name
             FROM expenses ex
             LEFT JOIN users u ON u.id = ex.created_by
             WHERE ex.is_deleted = 0 AND ex.status != 'Voided'
               AND ex.category IN ('Blood Bags Purchase', 'Blood Stock Purchase')
               AND LOWER(TRIM(COALESCE(ex.vendor_name, ''))) = LOWER(?)
               AND ex.description LIKE ?
             ORDER BY ex.id DESC LIMIT 1",
            [$supplier, '%' . $barcode . '%']
        );
        if ($byBag) {
            return $byBag;
        }
    }
    if (!empty($unit['created_at'])) {
        return db_fetch_one(
            "SELECT ex.*, COALESCE(u.full_name, 'Staff') AS staff_name
             FROM expenses ex
             LEFT JOIN users u ON u.id = ex.created_by
             WHERE ex.is_deleted = 0 AND ex.status != 'Voided'
               AND ex.category IN ('Blood Bags Purchase', 'Blood Stock Purchase')
               AND LOWER(TRIM(COALESCE(ex.vendor_name, ''))) = LOWER(?)
               AND ABS(TIMESTAMPDIFF(SECOND, ex.created_at, ?)) <= 30
             ORDER BY ex.id DESC LIMIT 1",
            [$supplier, (string)$unit['created_at']]
        );
    }
    return null;
}

/**
 * Unified Daily / Shift Working Summary (Stock In, Stock Out, Payments, Payables, Group Matrix).
 * Reused by both pages/daily_report.php and pages/dashboard.php ("Current Progress Datewise").
 */
function bbms_get_daily_working_summary(
    string $reportDate,
    ?int $staffUserId = null,
    ?string $sinceDt = null,
    ?string $untilDt = null,
    float $openingCash = 0.0
): array {
    bbms_separation_ensure();
    bbms_consumables_ensure();
    bbms_ensure_issue_donor_overrides_table();
    bbms_ensure_issue_share_columns();

    $useShiftWindow = ($sinceDt !== null && $sinceDt !== '');
    $endDt = ($untilDt !== null && $untilDt !== '') ? $untilDt : date('Y-m-d H:i:s');

    $buildTimeWhere = function (string $dateCol, string $dtCol) use ($useShiftWindow, $reportDate, $sinceDt, $untilDt, $endDt): array {
        if ($useShiftWindow) {
            if ($untilDt !== null && $untilDt !== '') {
                return ["{$dtCol} BETWEEN ? AND ?", [$sinceDt, $endDt]];
            }
            return ["{$dtCol} >= ?", [$sinceDt]];
        }
        return ["DATE({$dateCol}) = ?", [$reportDate]];
    };

    // 1. Stock Out (Issued / Sold Bags) + Direct Replacement Bleeds (activity only, excluded from Stock Out counts)
    [$outWhere, $outParams] = $buildTimeWhere('bi.issue_datetime', 'bi.issue_datetime');
    $issueSelectSql = "SELECT bi.id AS issue_id, bi.issue_code, bi.voucher_number, bi.issue_datetime, bi.received_by, bi.notes,
                      bi.ref_by, bi.share_amount, bi.share_paid,
                      COALESCE(NULLIF(bi.report_patient_name, ''), p.full_name) AS patient_name,
                      p.contact_phone,
                      COALESCE(NULLIF(bi.report_hospital_name, ''), h.hospital_name) AS hospital_name,
                      h.hospital_name AS bill_party_name,
                      COALESCE(u.full_name, 'Staff') AS staff_name,
                      sol.sep_code,
                      COALESCE((SELECT GROUP_CONCAT(DISTINCT COALESCE(NULLIF(iudo.donor_name, ''), CASE WHEN d2.donor_type = 'External Purchase' THEN NULL ELSE d2.full_name END) SEPARATOR ', ')
                                FROM blood_issue_items bii2
                                INNER JOIN blood_units bu2 ON bu2.id = bii2.blood_unit_id
                                LEFT JOIN donors d2 ON d2.id = bu2.donor_id
                                LEFT JOIN issue_unit_donor_overrides iudo ON iudo.issue_id = bi.id AND iudo.blood_unit_id = bii2.blood_unit_id
                                WHERE bii2.issue_id = bi.id), '') AS donor_names,
                      COALESCE((SELECT GROUP_CONCAT(CONCAT(bii.unit_barcode, ' (', bii.blood_group, ' ', bc.short_code, ')') SEPARATOR ', ')
                                FROM blood_issue_items bii
                                INNER JOIN blood_components bc ON bc.id = bii.component_id
                                WHERE bii.issue_id = bi.id), '') AS bags_list,
                      COALESCE((SELECT SUM(bii.quantity) FROM blood_issue_items bii WHERE bii.issue_id = bi.id), 0) AS bag_qty,
                      COALESCE((SELECT inv.total_amount FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 ORDER BY inv.id DESC LIMIT 1), 0) AS total_amount,
                      COALESCE((SELECT inv.paid_amount FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 ORDER BY inv.id DESC LIMIT 1), 0) AS paid_amount,
                      COALESCE((SELECT inv.balance_amount FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 ORDER BY inv.id DESC LIMIT 1), 0) AS balance_amount,
                      COALESCE((SELECT inv.status FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 ORDER BY inv.id DESC LIMIT 1), 'Paid') AS inv_status
               FROM blood_issues bi
               INNER JOIN patients p ON p.id = bi.patient_id
               INNER JOIN hospitals h ON h.id = bi.hospital_id
               LEFT JOIN users u ON u.id = bi.issued_by
               LEFT JOIN separation_only_logs sol ON sol.issue_id = bi.id";
    $staffWhereSql = ($staffUserId !== null && $staffUserId > 0) ? " AND bi.issued_by = ?" : "";
    $issueQueryParams = ($staffUserId !== null && $staffUserId > 0) ? array_merge($outParams, [$staffUserId]) : $outParams;

    $stockOutRows = db_fetch_all(
        "{$issueSelectSql} WHERE bi.status != 'Voided' AND COALESCE(bi.transport_details, '') != 'Direct Replacement Bleed' AND {$outWhere}{$staffWhereSql} ORDER BY bi.issue_datetime DESC, bi.id DESC",
        $issueQueryParams
    );
    $directBleedRows = db_fetch_all(
        "{$issueSelectSql} WHERE bi.status != 'Voided' AND COALESCE(bi.transport_details, '') = 'Direct Replacement Bleed' AND {$outWhere}{$staffWhereSql} ORDER BY bi.issue_datetime DESC, bi.id DESC",
        $issueQueryParams
    );

    // Group-wise Stock Out breakdown
    [$outItemWhere, $outItemParams] = $buildTimeWhere('bi.issue_datetime', 'bi.issue_datetime');
    $outItemSql = "SELECT bii.blood_group AS bg, bc.code AS comp_code,
                          CASE WHEN EXISTS (SELECT 1 FROM separation_only_logs sol WHERE sol.issue_id = bi.id)
                                    OR COALESCE(bi.notes, '') LIKE '%Component Separation%'
                               THEN 1 ELSE 0 END AS is_sep,
                          SUM(bii.quantity) AS qty
                   FROM blood_issue_items bii
                   INNER JOIN blood_issues bi ON bi.id = bii.issue_id
                   INNER JOIN blood_components bc ON bc.id = bii.component_id
                   WHERE bi.status != 'Voided' AND COALESCE(bi.transport_details, '') != 'Direct Replacement Bleed' AND {$outItemWhere}";
    if ($staffUserId !== null && $staffUserId > 0) {
        $outItemSql .= " AND bi.issued_by = ?";
        $outItemParams[] = $staffUserId;
    }
    $outItemSql .= " GROUP BY bii.blood_group, bc.code, is_sep";
    $outByGroupRows = db_fetch_all($outItemSql, $outItemParams);

    // 2. Stock In (Ready Stock ONLY: direct non-pending entries in window, OR pending-stock bags APPROVED into Ready during window)
    [$inWhereBase, $inParamsBase] = $buildTimeWhere('bu.collection_datetime', 'bu.created_at');
    [$imAppWhere, $imAppParams] = $buildTimeWhere('im.transaction_at', 'im.transaction_at');
    $inWhere = "bu.inventory_status != 'Testing Pending'
                AND NOT EXISTS (SELECT 1 FROM inventory_movements imr WHERE imr.blood_unit_id = bu.id AND imr.from_status = 'Testing Pending' AND imr.to_status = 'Discarded')
                AND (
                    (NOT EXISTS (SELECT 1 FROM inventory_movements imp WHERE imp.blood_unit_id = bu.id AND imp.to_status = 'Testing Pending') AND ({$inWhereBase}))
                    OR EXISTS (SELECT 1 FROM inventory_movements im WHERE im.blood_unit_id = bu.id AND im.to_status = 'Available' AND (im.from_status = 'Testing Pending' OR im.reference_type = 'pending_approval') AND ({$imAppWhere}))
                )";
    $inParams = array_merge($inParamsBase, $imAppParams);
    $inSql = "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.inventory_status,
                     bu.is_quarantined, bu.expiry_date, bu.collection_datetime, bu.created_at, bu.notes,
                     bc.code AS comp_code, bc.short_code AS comp_short,
                     d.donor_type, d.full_name AS source_name,
                     COALESCE(don.donation_type, '') AS donation_type,
                     COALESCE(u.full_name, 'Staff') AS staff_name,
                     COALESCE((SELECT im_app.transaction_at FROM inventory_movements im_app
                               WHERE im_app.blood_unit_id = bu.id
                                 AND im_app.to_status = 'Available'
                                 AND (im_app.from_status = 'Testing Pending' OR im_app.reference_type = 'pending_approval')
                               ORDER BY im_app.id DESC LIMIT 1), '') AS approved_at,
                     COALESCE((SELECT bi2.id FROM blood_issue_items bii2
                               INNER JOIN blood_units bu2 ON bu2.id = bii2.blood_unit_id
                               INNER JOIN blood_issues bi2 ON bi2.id = bii2.issue_id
                               WHERE bu2.donation_id = bu.donation_id AND bu.donation_id IS NOT NULL AND bi2.status != 'Voided'
                               ORDER BY bi2.id DESC LIMIT 1), 0) AS linked_issue_id,
                     COALESCE((SELECT p2.full_name FROM blood_issue_items bii2
                               INNER JOIN blood_units bu2 ON bu2.id = bii2.blood_unit_id
                               INNER JOIN blood_issues bi2 ON bi2.id = bii2.issue_id
                               INNER JOIN patients p2 ON p2.id = bi2.patient_id
                               WHERE bu2.donation_id = bu.donation_id AND bu.donation_id IS NOT NULL AND bi2.status != 'Voided'
                               ORDER BY bi2.id DESC LIMIT 1), '') AS linked_patient_name,
                     COALESCE((SELECT h2.hospital_name FROM blood_issue_items bii2
                               INNER JOIN blood_units bu2 ON bu2.id = bii2.blood_unit_id
                               INNER JOIN blood_issues bi2 ON bi2.id = bii2.issue_id
                               INNER JOIN hospitals h2 ON h2.id = bi2.hospital_id
                               WHERE bu2.donation_id = bu.donation_id AND bu.donation_id IS NOT NULL AND bi2.status != 'Voided'
                               ORDER BY bi2.id DESC LIMIT 1), '') AS linked_hospital_name
              FROM blood_units bu
              INNER JOIN blood_components bc ON bc.id = bu.component_id
              INNER JOIN donors d ON d.id = bu.donor_id
              LEFT JOIN donations don ON don.id = bu.donation_id
              LEFT JOIN users u ON u.id = bu.collection_staff_id
              WHERE bu.is_deleted = 0 AND COALESCE(bu.notes, '') NOT LIKE 'Direct Bleed %: Issued]%' AND {$inWhere}";
    if ($staffUserId !== null && $staffUserId > 0) {
        $inSql .= " AND bu.collection_staff_id = ?";
        $inParams[] = $staffUserId;
    }
    $inSql .= " ORDER BY bu.id DESC";
    $stockInRows = db_fetch_all($inSql, $inParams);

    // 2a. Pending / Side Stock entered in this window (tracked separately so Ready Stock math stays exact)
    [$pendMovWhere, $pendMovParams] = $buildTimeWhere('im.transaction_at', 'im.transaction_at');
    [$pendBaseWhere, $pendBaseParams] = $buildTimeWhere('bu.collection_datetime', 'bu.created_at');
    [$imDoneWhere, $imDoneParams] = $buildTimeWhere('im_done.transaction_at', 'im_done.transaction_at');
    $pendSql = "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.inventory_status,
                       bu.is_quarantined, bu.expiry_date, bu.collection_datetime, bu.created_at, bu.notes,
                       bc.code AS comp_code, bc.short_code AS comp_short,
                       d.donor_type, d.full_name AS source_name,
                       COALESCE(don.donation_type, '') AS donation_type,
                       COALESCE(u.full_name, 'Staff') AS staff_name,
                       COALESCE((SELECT im_p.transaction_at FROM inventory_movements im_p
                                 WHERE im_p.blood_unit_id = bu.id AND im_p.to_status = 'Testing Pending'
                                 ORDER BY im_p.id ASC LIMIT 1), bu.created_at) AS pending_at
                FROM blood_units bu
                INNER JOIN blood_components bc ON bc.id = bu.component_id
                INNER JOIN donors d ON d.id = bu.donor_id
                LEFT JOIN donations don ON don.id = bu.donation_id
                LEFT JOIN users u ON u.id = bu.collection_staff_id
                WHERE bu.is_deleted = 0
                  AND NOT EXISTS (
                      SELECT 1 FROM inventory_movements im_done
                      WHERE im_done.blood_unit_id = bu.id
                        AND im_done.to_status = 'Available'
                        AND (im_done.from_status = 'Testing Pending' OR im_done.reference_type = 'pending_approval')
                        AND ({$imDoneWhere})
                  )
                  AND (
                      EXISTS (SELECT 1 FROM inventory_movements im WHERE im.blood_unit_id = bu.id AND im.to_status = 'Testing Pending' AND ({$pendMovWhere}))
                      OR (bu.inventory_status = 'Testing Pending' AND NOT EXISTS (SELECT 1 FROM inventory_movements im2 WHERE im2.blood_unit_id = bu.id AND im2.to_status = 'Testing Pending') AND ({$pendBaseWhere}))
                  )";
    $pendParams = array_merge($imDoneParams, $pendMovParams, $pendBaseParams);
    if ($staffUserId !== null && $staffUserId > 0) {
        $pendSql .= " AND bu.collection_staff_id = ?";
        $pendParams[] = $staffUserId;
    }
    $pendSql .= " ORDER BY bu.id DESC";
    $pendingInRows = db_fetch_all($pendSql, $pendParams);

    // 2b. Stock Discards (from Ready / Available / Reserved / Quarantined inventory — excludes Pending Stock rejections never in Ready stock)
    [$dscWhere, $dscParams] = $buildTimeWhere('im.transaction_at', 'im.transaction_at');
    $dscSql = "SELECT im.id AS movement_id, im.blood_unit_id, im.from_status, im.transaction_at, im.reason, im.reference_code,
                      bu.barcode, COALESCE(NULLIF(bu.confirmed_blood_group,''), bu.initial_blood_group) AS blood_group,
                      bc.code AS comp_code, bc.short_code AS comp_short,
                      COALESCE(d.full_name, '') AS donor_name,
                      COALESCE(u.full_name, 'Staff') AS staff_name
               FROM inventory_movements im
               INNER JOIN blood_units bu ON bu.id = im.blood_unit_id
               INNER JOIN blood_components bc ON bc.id = bu.component_id
               LEFT JOIN donors d ON d.id = bu.donor_id
               LEFT JOIN users u ON u.id = im.user_id
               WHERE bu.is_deleted = 0
                 AND im.to_status = 'Discarded'
                 AND COALESCE(im.from_status, '') != 'Testing Pending'
                 AND {$dscWhere}";
    if ($staffUserId !== null && $staffUserId > 0) {
        $dscSql .= " AND im.user_id = ?";
        $dscParams[] = $staffUserId;
    }
    $dscSql .= " ORDER BY im.id DESC";
    $discardRows = db_fetch_all($dscSql, $dscParams);

    // 2c. Stock Returns (Issued bags returned/restored back to Available Ready stock)
    [$retWhere, $retParams] = $buildTimeWhere('im.transaction_at', 'im.transaction_at');
    $retSql = "SELECT im.id AS movement_id, im.blood_unit_id, im.from_status, im.transaction_at, im.reason, im.reference_code,
                      bu.barcode, COALESCE(NULLIF(bu.confirmed_blood_group,''), bu.initial_blood_group) AS blood_group,
                      bc.code AS comp_code, bc.short_code AS comp_short,
                      COALESCE(d.full_name, '') AS donor_name,
                      COALESCE(u.full_name, 'Staff') AS staff_name
               FROM inventory_movements im
               INNER JOIN blood_units bu ON bu.id = im.blood_unit_id
               INNER JOIN blood_components bc ON bc.id = bu.component_id
               LEFT JOIN donors d ON d.id = bu.donor_id
               LEFT JOIN users u ON u.id = im.user_id
               WHERE bu.is_deleted = 0
                 AND im.from_status = 'Issued'
                 AND im.to_status = 'Available'
                 AND {$retWhere}";
    if ($staffUserId !== null && $staffUserId > 0) {
        $retSql .= " AND im.user_id = ?";
        $retParams[] = $staffUserId;
    }
    $retSql .= " ORDER BY im.id DESC";
    $returnRows = db_fetch_all($retSql, $retParams);

    // 3. Payments Collected (Cash, Bank, Refunds - includes Sales, Separation Fees & Due/Khata collections)
    [$payWhere, $payParams] = $buildTimeWhere('py.payment_date', 'py.created_at');
    $paySql = "SELECT py.*, inv.invoice_number, inv.issue_id, h.hospital_name, p.full_name AS patient_name,
                      COALESCE(u.full_name, 'Staff') AS staff_name
               FROM payments py
               LEFT JOIN invoices inv ON inv.id = py.invoice_id
               LEFT JOIN hospitals h ON h.id = py.hospital_id
               LEFT JOIN patients p ON p.id = inv.patient_id
               LEFT JOIN users u ON u.id = py.received_by
               WHERE py.status = 'Completed' AND {$payWhere}";
    if ($staffUserId !== null && $staffUserId > 0) {
        $paySql .= " AND py.received_by = ?";
        $payParams[] = $staffUserId;
    }
    $paySql .= " ORDER BY py.id DESC";
    $paymentRows = db_fetch_all($paySql, $payParams);

    // 3b. Include Pure Ledger Receipt Vouchers (RV-...) and Payable Payment Vouchers (PV-...) from Party Khata
    bbms_ensure_ledger_vouchers_table();
    [$plvWhere, $plvParams] = $buildTimeWhere('plv.voucher_date', 'plv.created_at');
    $plvSql = "SELECT plv.*, COALESCE(u.full_name, 'Staff') AS staff_name
               FROM party_ledger_vouchers plv
               LEFT JOIN users u ON u.id = plv.created_by
               WHERE plv.status = 'Active' AND {$plvWhere}";
    if ($staffUserId !== null && $staffUserId > 0) {
        $plvSql .= " AND plv.created_by = ?";
        $plvParams[] = $staffUserId;
    }
    $plvSql .= " ORDER BY plv.id DESC";
    $plvRows = db_fetch_all($plvSql, $plvParams);
    $plvPayableExpenses = [];
    foreach ($plvRows as $plv) {
        if (($plv['ledger_side'] ?? '') === 'receivable') {
            $paymentRows[] = [
                'id' => 900000000 + (int)$plv['id'],
                'issue_id' => 0,
                'receipt_number' => (string)$plv['voucher_code'],
                'invoice_number' => '',
                'patient_name' => (string)$plv['party_name'],
                'hospital_name' => (string)$plv['party_name'],
                'payment_type' => 'Khata Receipt',
                'payment_method' => (string)$plv['payment_method'],
                'amount' => (float)$plv['amount'],
                'is_refund' => 0,
                'notes' => (string)($plv['notes'] ?? ''),
                'created_at' => (string)$plv['created_at'],
                'payment_date' => (string)$plv['voucher_date'],
                'staff_name' => (string)($plv['staff_name'] ?? 'Staff'),
            ];
        } elseif (($plv['ledger_side'] ?? '') === 'payable') {
            $plvPayableExpenses[] = [
                'id' => 900000000 + (int)$plv['id'],
                'expense_code' => (string)$plv['voucher_code'],
                'expense_date' => (string)$plv['voucher_date'],
                'category' => 'Supplier Payable Paid',
                'amount' => (float)$plv['amount'],
                'payment_method' => (string)$plv['payment_method'],
                'vendor_name' => (string)$plv['party_name'],
                'description' => (string)($plv['notes'] ?? ''),
                'created_at' => (string)$plv['created_at'],
                'staff_name' => (string)($plv['staff_name'] ?? 'Staff'),
            ];
        }
    }

    // 4. Invoices / Credit Sales with Due created in period
    [$invWhere, $invParams] = $buildTimeWhere('inv.invoice_date', 'inv.created_at');
    $invDueSql = "SELECT inv.id, inv.invoice_number, inv.invoice_date, inv.total_amount, inv.paid_amount, inv.balance_amount,
                         h.hospital_name, p.full_name AS patient_name, p.contact_phone
                  FROM invoices inv
                  LEFT JOIN hospitals h ON h.id = inv.hospital_id
                  LEFT JOIN patients p ON p.id = inv.patient_id
                  WHERE inv.is_deleted = 0 AND inv.status IN ('Unpaid','Partially Paid') AND inv.balance_amount > 0 AND {$invWhere}";
    if ($staffUserId !== null && $staffUserId > 0) {
        $invDueSql .= " AND inv.created_by = ?";
        $invParams[] = $staffUserId;
    }
    $invDueSql .= " ORDER BY inv.id DESC";
    $receivableDueRows = db_fetch_all($invDueSql, $invParams);

    // 5. Expenses & Stock Purchases (Cash Paid, Bank Paid, Supplier Due Payable)
    [$expWhere, $expParams] = $buildTimeWhere('ex.expense_date', 'ex.created_at');
    $expSql = "SELECT ex.*, COALESCE(u.full_name, 'Staff') AS staff_name
               FROM expenses ex
               LEFT JOIN users u ON u.id = ex.created_by
               WHERE ex.is_deleted = 0 AND ex.status != 'Voided' AND {$expWhere}";
    if ($staffUserId !== null && $staffUserId > 0) {
        $expSql .= " AND ex.created_by = ?";
        $expParams[] = $staffUserId;
    }
    $expSql .= " ORDER BY ex.id DESC";
    $rawExpenseRows = db_fetch_all($expSql, $expParams);

    // Exclude Pending-Stock purchase expenses on the entry date while bags are Testing Pending;
    // their Purchase In + cost apply on the exact date/shift when each bag or batch is Approved into Ready Stock.
    $expenseRows = [];
    foreach ($rawExpenseRows as $ex) {
        if (in_array((string)($ex['category'] ?? ''), ['Blood Bags Purchase', 'Blood Stock Purchase'], true)) {
            $linkedUnits = bbms_find_units_for_purchase_expense($ex);
            $hasPendingOrigin = false;
            foreach ($linkedUnits as $lu) {
                if (!empty($lu['was_pending'])) {
                    $hasPendingOrigin = true;
                    break;
                }
            }
            if ($hasPendingOrigin) {
                continue;
            }
        }
        $expenseRows[] = $ex;
    }
    foreach ($plvPayableExpenses as $pExp) {
        $expenseRows[] = $pExp;
    }

    // Reconcile Pending Stock approvals that happened inside this window -> grouped Purchase In + allocated cost
    $approvedPendingGroups = [];
    foreach ($stockInRows as $si) {
        if (empty($si['approved_at']) || ($si['donor_type'] ?? '') !== 'External Purchase') {
            continue;
        }
        $linkedExp = bbms_find_purchase_expense_for_unit($si);
        if ($linkedExp) {
            $gKey = 'exp_' . (int)$linkedExp['id'];
        } else {
            $supSlug = strtolower(trim(preg_replace('/\s+/', ' ', (string)($si['source_name'] ?? ''))));
            $gKey = 'noexp_' . $supSlug . '_' . (int)floor((int)strtotime((string)$si['approved_at']) / 60);
        }
        if (!isset($approvedPendingGroups[$gKey])) {
            $approvedPendingGroups[$gKey] = [
                'expense' => $linkedExp,
                'units' => [],
                'alloc_amount' => 0.0,
            ];
        }
        $approvedPendingGroups[$gKey]['units'][] = $si;
    }
    foreach ($approvedPendingGroups as $gKey => &$apg) {
        $ex = $apg['expense'];
        if (!$ex) {
            continue;
        }
        $allBatchUnits = bbms_find_units_for_purchase_expense($ex);
        $descQty = 0;
        if (preg_match('/Purchased\s+(\d+)\s+blood bag/i', (string)($ex['description'] ?? ''), $qm)) {
            $descQty = (int)$qm[1];
        }
        $totalBatchQty = max(count($allBatchUnits), $descQty, count($apg['units']), 1);
        $expAmt = (float)$ex['amount'];
        if (count($apg['units']) >= $totalBatchQty) {
            $allocAmt = $expAmt;
        } else {
            $groupRatesOk = true;
            $groupRateSum = 0.0;
            foreach ($apg['units'] as $gu) {
                $r = bbms_extract_unit_rate_from_notes($gu['notes'] ?? null);
                if ($r === null) {
                    $groupRatesOk = false;
                    break;
                }
                $groupRateSum += $r;
            }
            $batchRatesOk = !empty($allBatchUnits);
            $batchRateSum = 0.0;
            foreach ($allBatchUnits as $buItem) {
                $r = bbms_extract_unit_rate_from_notes($buItem['notes'] ?? null);
                if ($r === null) {
                    $batchRatesOk = false;
                    break;
                }
                $batchRateSum += $r;
            }
            if ($groupRatesOk && $batchRatesOk && abs($batchRateSum - $expAmt) <= 1.0) {
                $allocAmt = round($groupRateSum, 2);
            } else {
                $allocAmt = round($expAmt * count($apg['units']) / $totalBatchQty, 2);
            }
        }
        $apg['alloc_amount'] = $allocAmt;
    }
    unset($apg);
    $approvedPendingPurchases = array_values($approvedPendingGroups);

    // 6. Separation Only Logs
    [$sepWhere, $sepParams] = $buildTimeWhere('sol.created_at', 'sol.created_at');
    $sepSql = "SELECT sol.*, COALESCE(u.full_name, 'Staff') AS staff_name
               FROM separation_only_logs sol
               LEFT JOIN users u ON u.id = sol.created_by
               WHERE {$sepWhere}";
    if ($staffUserId !== null && $staffUserId > 0) {
        $sepSql .= " AND sol.created_by = ?";
        $sepParams[] = $staffUserId;
    }
    $sepSql .= " ORDER BY sol.id DESC";
    $separationRows = db_fetch_all($sepSql, $sepParams);

    // 7. Consumable Movements
    [$consWhere, $consParams] = $buildTimeWhere('cm.created_at', 'cm.created_at');
    $consSql = "SELECT cm.*, ci.item_name, ci.unit_label, COALESCE(u.full_name, 'Staff') AS staff_name
                FROM consumable_movements cm
                INNER JOIN consumable_items ci ON ci.id = cm.consumable_id
                LEFT JOIN users u ON u.id = cm.user_id
                WHERE {$consWhere}";
    if ($staffUserId !== null && $staffUserId > 0) {
        $consSql .= " AND cm.user_id = ?";
        $consParams[] = $staffUserId;
    }
    $consSql .= " ORDER BY cm.id DESC";
    $consumableMovRows = db_fetch_all($consSql, $consParams);

    // 8. Bags whose expiry_date fell on this date and are still Available/Reserved (awaiting Extend Expiry or Discard)
    $expiredOnDateRows = db_fetch_all(
        "SELECT bu.id, bu.barcode, bu.initial_blood_group, bu.confirmed_blood_group, bu.expiry_date, bu.inventory_status,
                bc.short_code AS comp_short, dnr.full_name AS source_name, dnr.donor_type
         FROM blood_units bu
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         INNER JOIN donors dnr ON dnr.id = bu.donor_id
         WHERE bu.is_deleted = 0
           AND bu.inventory_status IN ('Available', 'Reserved')
           AND bu.expiry_date < CURDATE()
           AND (bu.expiry_date = ? OR (? = CURDATE() AND bu.expiry_date = DATE_SUB(CURDATE(), INTERVAL 1 DAY)))
         ORDER BY bu.id DESC",
        [$reportDate, $reportDate],
        'ss'
    );

    // Compute totals cleanly
    $totals = [
        'opening_cash' => round($openingCash, 2),
        'bags_in' => count($stockInRows),
        'bags_in_purchased' => 0,
        'bags_in_donated' => 0,
        'bags_in_separation' => 0,
        'bags_in_pending' => 0,
        'bags_in_pending_window' => count($pendingInRows),
        'bags_out' => 0,
        'bags_discarded' => 0,
        'out_tx_count' => count($stockOutRows),
        'sales_billed' => 0.0,
        'cash_in' => 0.0,
        'bank_in' => 0.0,
        'cash_refund' => 0.0,
        'bank_refund' => 0.0,
        'receivable_due' => 0.0,
        'due_received' => 0.0,
        'due_received_cash' => 0.0,
        'due_received_bank' => 0.0,
        'sale_cash_in' => 0.0,
        'sale_bank_in' => 0.0,
        'cash_out' => 0.0,
        'bank_out' => 0.0,
        'payable_due' => 0.0,
        'issue_share_unpaid' => 0.0,
        'issue_share_paid' => 0.0,
        'separation_count' => count($separationRows),
        'separation_fees' => 0.0,
        'net_cash_hand' => 0.0,
    ];

    $groupMovement = [];
    foreach (get_blood_groups() as $g) {
        $groupMovement[$g] = ['in' => 0, 'out' => 0, 'discard' => 0, 'pending' => 0];
    }
    $groupMovement['FFP'] = ['in' => 0, 'out' => 0, 'discard' => 0, 'pending' => 0];
    $groupMovement['SEPARATION_ONLY'] = ['in' => 0, 'out' => 0, 'discard' => 0, 'pending' => 0];

    foreach ($stockInRows as $si) {
        $bg = $si['confirmed_blood_group'] ?: $si['initial_blood_group'];
        $isSepIn = (($si['donation_type'] ?? '') === 'Separation Only' || stripos((string)$si['notes'], 'Separation Only') !== false);
        if ($isSepIn) {
            $groupMovement['SEPARATION_ONLY']['in']++;
            $totals['bags_in_separation']++;
            $totals['bags_in_donated']++;
        } elseif ($si['donor_type'] === 'External Purchase') {
            $totals['bags_in_purchased']++;
        } else {
            $totals['bags_in_donated']++;
        }
        if ($si['comp_code'] === 'FFP' || $bg === 'FFP') {
            $groupMovement['FFP']['in']++;
        } elseif (isset($groupMovement[$bg])) {
            $groupMovement[$bg]['in']++;
        }
        if ($si['inventory_status'] === 'Testing Pending' && (int)$si['is_quarantined'] === 1) {
            $totals['bags_in_pending']++;
        }
    }

    foreach ($pendingInRows as $pi) {
        $pBg = $pi['confirmed_blood_group'] ?: $pi['initial_blood_group'];
        if ($pi['comp_code'] === 'FFP' || $pBg === 'FFP') {
            $groupMovement['FFP']['pending']++;
        } elseif (isset($groupMovement[$pBg])) {
            $groupMovement[$pBg]['pending']++;
        }
    }

    foreach ($outByGroupRows as $ob) {
        $qty = (int)$ob['qty'];
        if ((int)($ob['is_sep'] ?? 0) === 1) {
            $groupMovement['SEPARATION_ONLY']['out'] += $qty;
        }
        if ($ob['comp_code'] === 'FFP' || $ob['bg'] === 'FFP') {
            $groupMovement['FFP']['out'] += $qty;
        } elseif (isset($groupMovement[$ob['bg']])) {
            $groupMovement[$ob['bg']]['out'] += $qty;
        }
    }

    foreach ($discardRows as $dr) {
        $totals['bags_discarded']++;
        $dBg = (string)$dr['blood_group'];
        if ($dr['comp_code'] === 'FFP' || $dBg === 'FFP') {
            $groupMovement['FFP']['discard']++;
        } elseif (isset($groupMovement[$dBg])) {
            $groupMovement[$dBg]['discard']++;
        }
    }

    foreach ($stockOutRows as $so) {
        $totals['bags_out'] += (int)$so['bag_qty'];
        $totals['sales_billed'] += (float)$so['total_amount'];
        $shAmt = (float)($so['share_amount'] ?? 0);
        if ($shAmt > 0.009) {
            if (!empty($so['share_paid'])) {
                $totals['issue_share_paid'] += $shAmt;
            } else {
                $totals['issue_share_unpaid'] += $shAmt;
                $totals['payable_due'] += $shAmt;
            }
        }
    }
    foreach ($directBleedRows as $dbRow) {
        $shAmt = (float)($dbRow['share_amount'] ?? 0);
        if ($shAmt > 0.009) {
            if (!empty($dbRow['share_paid'])) {
                $totals['issue_share_paid'] += $shAmt;
            } else {
                $totals['issue_share_unpaid'] += $shAmt;
                $totals['payable_due'] += $shAmt;
            }
        }
    }

    $windowIssueIds = [];
    foreach ($stockOutRows as $so) {
        $windowIssueIds[(int)$so['issue_id']] = true;
    }
    foreach ($directBleedRows as $dbRow) {
        $windowIssueIds[(int)$dbRow['issue_id']] = true;
    }

    foreach ($paymentRows as $py) {
        $amt = (float)$py['amount'];
        $isCash = (strtolower(trim((string)$py['payment_method'])) === 'cash');
        if ((int)$py['is_refund'] === 1) {
            if ($isCash) {
                $totals['cash_refund'] += $amt;
            } else {
                $totals['bank_refund'] += $amt;
            }
        } else {
            $pyIssueId = (int)($py['issue_id'] ?? 0);
            $isDueCollection = ($pyIssueId <= 0 || !isset($windowIssueIds[$pyIssueId]));
            if ($isCash) {
                $totals['cash_in'] += $amt;
                if ($isDueCollection) {
                    $totals['due_received'] += $amt;
                    $totals['due_received_cash'] += $amt;
                }
            } else {
                $totals['bank_in'] += $amt;
                if ($isDueCollection) {
                    $totals['due_received'] += $amt;
                    $totals['due_received_bank'] += $amt;
                }
            }
        }
    }
    $totals['sale_cash_in'] = round(max(0.0, $totals['cash_in'] - $totals['due_received_cash']), 2);
    $totals['sale_bank_in'] = round(max(0.0, $totals['bank_in'] - $totals['due_received_bank']), 2);

    foreach ($receivableDueRows as $rd) {
        $totals['receivable_due'] += (float)$rd['balance_amount'];
    }

    foreach ($expenseRows as $ex) {
        $amt = (float)$ex['amount'];
        $pm = (string)$ex['payment_method'];
        if (stripos($pm, 'Due') !== false) {
            $totals['payable_due'] += $amt;
        } elseif (strtolower(trim($pm)) === 'cash') {
            $totals['cash_out'] += $amt;
        } else {
            $totals['bank_out'] += $amt;
        }
    }
    foreach ($approvedPendingPurchases as $apg) {
        $ex = $apg['expense'];
        if (!$ex) {
            continue;
        }
        $allocAmt = (float)$apg['alloc_amount'];
        $pm = (string)$ex['payment_method'];
        if (stripos($pm, 'Due') !== false) {
            $totals['payable_due'] += $allocAmt;
        } elseif (strtolower(trim($pm)) === 'cash') {
            $totals['cash_out'] += $allocAmt;
        } else {
            $totals['bank_out'] += $allocAmt;
        }
    }

    foreach ($separationRows as $sp) {
        $totals['separation_fees'] += (float)$sp['fee_amount'];
    }

    $totals['net_cash_hand'] = round(
        $totals['opening_cash'] + $totals['cash_in'] - $totals['cash_refund'] - $totals['cash_out'],
        2
    );

    return [
        'date' => $reportDate,
        'use_shift_window' => $useShiftWindow,
        'since_dt' => $sinceDt,
        'until_dt' => $untilDt,
        'totals' => $totals,
        'group_movement' => $groupMovement,
        'stock_out_rows' => $stockOutRows,
        'direct_bleed_rows' => $directBleedRows,
        'stock_in_rows' => $stockInRows,
        'pending_in_rows' => $pendingInRows,
        'discard_rows' => $discardRows,
        'return_rows' => $returnRows,
        'payment_rows' => $paymentRows,
        'receivable_due_rows' => $receivableDueRows,
        'expense_rows' => $expenseRows,
        'approved_pending_purchases' => $approvedPendingPurchases,
        'separation_rows' => $separationRows,
        'consumable_movements' => $consumableMovRows,
        'expired_on_date_rows' => $expiredOnDateRows,
    ];
}

/**
 * Resolve date + shift filter ('morning', 'night', 'full_day', or explicit shift_id)
 * into exact window, matched shift rows, staff on duty display, and opening/closing snapshots.
 */
function bbms_resolve_shift_report_scope(string $dateYmd, string $shiftFilter = 'full_day', int $explicitShiftId = 0): array
{
    bbms_daily_report_ensure();
    $schedules = bbms_get_shift_schedules();
    $mStart = $schedules['morning']['start'] ?? '08:00';
    $mEnd = $schedules['morning']['end'] ?? '20:00';
    $nStart = $schedules['night']['start'] ?? '20:00';
    $nEnd = $schedules['night']['end'] ?? '08:00';
    $nextDate = date('Y-m-d', strtotime($dateYmd . ' +1 day'));

    if ($explicitShiftId > 0) {
        $sh = db_fetch_one("SELECT * FROM daily_shift_handovers WHERE id = ?", [$explicitShiftId], 'i');
        if ($sh) {
            return [
                'date' => $sh['shift_date'],
                'filter' => (stripos((string)$sh['shift_slot'], 'Night') !== false) ? 'night' : 'morning',
                'label' => ($sh['shift_slot'] ?: 'Shift') . ' (' . $sh['shift_code'] . ')',
                'use_window' => true,
                'since_dt' => $sh['started_at'],
                'until_dt' => $sh['ended_at'] ?: null,
                'opening_cash' => (float)$sh['opening_cash'],
                'opening_stock_json' => $sh['opening_stock_json'] ?: null,
                'closing_stock_json' => $sh['closing_stock_json'] ?: null,
                'matched_shifts' => [$sh],
                'staff_summary' => $sh['staff_name'] . ' (' . ($sh['attendance_status'] ?: 'Present') . ')',
                'shift_id' => (int)$sh['id'],
            ];
        }
    }

    if ($shiftFilter === 'morning') {
        $shifts = db_fetch_all(
            "SELECT * FROM daily_shift_handovers
             WHERE shift_date = ?
               AND (shift_slot LIKE '%Morning%' OR (TIME(started_at) >= '05:00:00' AND TIME(started_at) < ?))
             ORDER BY started_at ASC, id ASC",
            [$dateYmd, $mEnd . ':00']
        );
        $sinceDt = $dateYmd . ' ' . $mStart . ':00';
        $untilDt = $dateYmd . ' ' . $mEnd . ':00';
        $label = 'Morning Shift (' . date('h:i A', strtotime($mStart)) . ' - ' . date('h:i A', strtotime($mEnd)) . ')';
    } elseif ($shiftFilter === 'night') {
        $shifts = db_fetch_all(
            "SELECT * FROM daily_shift_handovers
             WHERE (shift_date = ? AND (shift_slot LIKE '%Night%' OR TIME(started_at) >= ?))
                OR (shift_date = ? AND TIME(started_at) < ?)
             ORDER BY started_at ASC, id ASC",
            [$dateYmd, $nStart . ':00', $nextDate, $nEnd . ':00']
        );
        $sinceDt = $dateYmd . ' ' . $nStart . ':00';
        $untilDt = $nextDate . ' ' . $nEnd . ':00';
        $label = 'Night Shift (' . date('h:i A', strtotime($nStart)) . ' - ' . date('h:i A', strtotime($nEnd)) . ')';
    } else {
        $shiftFilter = 'full_day';
        $shifts = db_fetch_all(
            "SELECT * FROM daily_shift_handovers
             WHERE (shift_date = ? AND TIME(started_at) >= '05:00:00')
                OR (shift_date = ? AND TIME(started_at) < ?)
             ORDER BY started_at ASC, id ASC",
            [$dateYmd, $nextDate, $nEnd . ':00']
        );
        if (empty($shifts)) {
            // Fallback to same-date shifts or full calendar date
            $shifts = db_fetch_all("SELECT * FROM daily_shift_handovers WHERE shift_date = ? ORDER BY started_at ASC, id ASC", [$dateYmd]);
        }
        $sinceDt = $dateYmd . ' 00:00:00';
        $untilDt = $dateYmd . ' 23:59:59';
        $label = 'Full Day (Morning + Night Shifts)';
    }

    if (!empty($shifts)) {
        $first = $shifts[0];
        $last = $shifts[count($shifts) - 1];
        $sinceDt = (string)$first['started_at'];
        $untilDt = !empty($last['ended_at']) ? (string)$last['ended_at'] : null;
        $openingCash = (float)$first['opening_cash'];
        $openingJson = $first['opening_stock_json'] ?: null;
        $closingJson = !empty($last['closing_stock_json']) ? $last['closing_stock_json'] : null;
        $staffParts = [];
        foreach ($shifts as $s) {
            $slotShort = stripos((string)$s['shift_slot'], 'Night') !== false ? 'Night' : 'Morning';
            $timeRange = date('h:i A', strtotime($s['started_at'])) . ' - ' . ($s['ended_at'] ? date('h:i A', strtotime($s['ended_at'])) : 'On Duty');
            $staffParts[] = "{$slotShort}: {$s['staff_name']} ({$timeRange})";
        }
        $staffSummary = implode(' | ', $staffParts);
        $shiftId = count($shifts) === 1 ? (int)$first['id'] : 0;
    } else {
        $openingCash = 0.0;
        $openingJson = null;
        $closingJson = null;
        $staffSummary = 'Time Window Only (No Shift Log Recorded)';
        $shiftId = 0;
    }

    return [
        'date' => $dateYmd,
        'filter' => $shiftFilter,
        'label' => $label,
        'use_window' => true,
        'since_dt' => $sinceDt,
        'until_dt' => $untilDt,
        'opening_cash' => $openingCash,
        'opening_stock_json' => $openingJson,
        'closing_stock_json' => $closingJson,
        'matched_shifts' => $shifts,
        'staff_summary' => $staffSummary,
        'shift_id' => $shiftId,
    ];
}

/**
 * Build chronological activity rows combining Stock Out, Direct Bleed, Stock In,
 * Separations, Consumables attached to transactions, Expenses, and standalone Khata Receipts.
 */
/**
 * Group Pending / Side Stock rows by supplier/batch so Register Sheets show
 * e.g. "Fazal Bhai (3): 1 A-, 1 B+, 1 AB+" and "Shahid Bhai (4): 2 A+, 1 O-, 1 AB+".
 */
function bbms_group_pending_by_supplier(array $pendingRows): array
{
    $batches = [];
    foreach ($pendingRows as $pi) {
        $sup = trim((string)($pi['source_name'] ?? '')) ?: 'Unknown Supplier';
        $key = strtolower(preg_replace('/\s+/', ' ', $sup));
        if (!isset($batches[$key])) {
            $batches[$key] = [
                'supplier' => $sup,
                'total' => 0,
                'groups' => [],
                'bags' => [],
            ];
        }
        $bgRaw = (string)(($pi['confirmed_blood_group'] ?? '') ?: ($pi['initial_blood_group'] ?? ''));
        $bgLbl = (($pi['comp_code'] ?? '') === 'FFP' || $bgRaw === 'FFP') ? 'FFP' : format_blood_group($bgRaw);
        $batches[$key]['total']++;
        $batches[$key]['groups'][$bgLbl] = ($batches[$key]['groups'][$bgLbl] ?? 0) + 1;
        $bagNo = bbms_display_bag_no((string)($pi['barcode'] ?? ''));
        if ($bagNo !== '') {
            $batches[$key]['bags'][] = $bagNo;
        }
    }
    return array_values($batches);
}

function bbms_comp_full_label(?string $shortCode): string
{
    $c = strtoupper(trim((string)$shortCode));
    return match ($c) {
        '', 'WB' => 'Whole Blood',
        'FFP' => 'FFP',
        'PCV', 'PRBC', 'RCC' => 'PCV',
        'PLT', 'PC' => 'Platelets',
        default => trim((string)$shortCode) ?: 'Whole Blood',
    };
}

/**
 * Parse raw grouped bags string ("barcode (BG COMP), ...") into Group-first summary + Bag # list.
 */
function bbms_format_group_bag_structured(?string $rawList): array
{
    $rawList = trim((string)$rawList);
    if ($rawList === '') {
        return ['group_display' => '—', 'bag_display' => ''];
    }
    $parts = array_filter(array_map('trim', explode(',', $rawList)));
    $groupsCount = [];
    $bagNos = [];
    foreach ($parts as $p) {
        if (preg_match('/^([^\s(]+)\s*\((.+?)\)$/', $p, $m)) {
            $rawBag = trim($m[1]);
            $inner = trim($m[2]);
            $compShort = 'WB';
            $bgRaw = $inner;
            if (preg_match('/^(.+?)\s+([A-Za-z0-9-]+)$/', $inner, $im)) {
                $bgRaw = trim($im[1]);
                $compShort = trim($im[2]);
            }
            $bgFmt = ($bgRaw === 'FFP') ? 'FFP' : format_blood_group($bgRaw);
            $compLbl = bbms_comp_full_label($compShort);
            $gKey = $bgFmt . '|' . $compLbl;
            $groupsCount[$gKey] = ($groupsCount[$gKey] ?? 0) + 1;
            $dispBag = bbms_display_bag_no($rawBag);
            $bagNos[] = $dispBag !== '' ? $dispBag : 'No Bag #';
        } else {
            $dispBag = bbms_display_bag_no($p);
            if ($dispBag !== '') {
                $bagNos[] = $dispBag;
            }
        }
    }
    $groupLabels = [];
    foreach ($groupsCount as $gKey => $cnt) {
        [$gBg, $gComp] = explode('|', $gKey);
        $groupLabels[] = $gBg . ' (' . $cnt . ' ' . $gComp . ')';
    }
    $noBagCount = 0;
    $realBags = [];
    foreach ($bagNos as $bn) {
        if ($bn === 'No Bag #') {
            $noBagCount++;
        } else {
            $realBags[] = $bn;
        }
    }
    $cleanBags = $realBags;
    if ($noBagCount > 0) {
        $cleanBags[] = $noBagCount > 1 ? "No Bag # x{$noBagCount}" : 'No Bag #';
    }
    return [
        'group_display' => !empty($groupLabels) ? implode(', ', $groupLabels) : bbms_format_bags_list($rawList),
        'bag_display' => !empty($cleanBags) ? 'Bag #: ' . implode(', ', $cleanBags) : '',
    ];
}

function bbms_build_shift_chronological_log(array $summary): array
{
    $rows = [];
    $allConsMovs = $summary['consumable_movements'] ?? [];
    $consumedConsIds = [];

    $matchConsForCode = function (string $code) use (&$allConsMovs, &$consumedConsIds): string {
        if ($code === '') {
            return '';
        }
        $parts = [];
        foreach ($allConsMovs as $cm) {
            $cmId = (int)$cm['id'];
            if (strpos((string)($cm['notes'] ?? ''), $code) !== false) {
                $consumedConsIds[$cmId] = true;
                $q = abs((int)$cm['qty_change']);
                $parts[] = $cm['item_name'] . ' x' . $q;
            }
        }
        return implode(', ', $parts);
    };

    // Index Separation Only rows so their component units & auto-created issue merge into ONE clean Separation entry
    $sepRowsList = $summary['separation_rows'] ?? [];
    $sepByIssueId = [];
    foreach ($sepRowsList as $spRow) {
        if (!empty($spRow['issue_id'])) {
            $sepByIssueId[(int)$spRow['issue_id']] = true;
        }
    }

    // Map receipts by invoice/issue if needed, and collect invoice_ids issued in this period
    $issuedIssueIds = [];
    $sepIssueMeta = [];
    foreach ($summary['stock_out_rows'] ?? [] as $so) {
        $issId = (int)$so['issue_id'];
        $issuedIssueIds[$issId] = true;
        if (!empty($so['sep_code']) || isset($sepByIssueId[$issId])) {
            $sepIssueMeta[$issId] = $so;
        }
    }
    foreach ($summary['direct_bleed_rows'] ?? [] as $dbRow) {
        $issuedIssueIds[(int)$dbRow['issue_id']] = true;
    }

    foreach ($summary['stock_out_rows'] ?? [] as $so) {
        $issId = (int)$so['issue_id'];
        if (isset($sepByIssueId[$issId]) && !empty($so['sep_code'])) {
            continue; // Rendered as one unified Separation Only row below
        }
        $code = (string)$so['issue_code'];
        $consTxt = $matchConsForCode($code);
        $tot = (float)$so['total_amount'];
        $paid = (float)$so['paid_amount'];
        $due = (float)$so['balance_amount'];
        $parsedBags = bbms_format_group_bag_structured($so['bags_list'] ?? '');
        $rows[] = [
            'sort_dt' => $so['issue_datetime'],
            'type' => 'OUT',
            'badge_cls' => 'bg-danger-subtle text-danger border border-danger-subtle',
            'type_label' => 'Stock Out',
            'ref' => $so['voucher_number'] ?: $code,
            'sub_ref' => $code,
            'party' => $so['patient_name'],
            'party_sub' => $so['hospital_name']
                . (!empty($so['bill_party_name']) && strcasecmp((string)$so['bill_party_name'], (string)$so['hospital_name']) !== 0 ? ' • Party: ' . $so['bill_party_name'] : '')
                . ($so['received_by'] ? ' • Recv: ' . $so['received_by'] : ''),
            'bag_detail' => bbms_format_bags_list($so['bags_list'] ?? ''),
            'group_display' => $parsedBags['group_display'],
            'bag_display' => $parsedBags['bag_display'],
            'donor' => $so['donor_names'] ?: '—',
            'consumables' => $consTxt !== '' ? $consTxt : '—',
            'amount_total' => $tot,
            'amount_paid' => $paid,
            'amount_due' => $due,
            'pay_mode' => $so['inv_status'] ?? 'Paid',
            'staff' => $so['staff_name'] ?? 'Staff',
        ];
    }

    foreach ($summary['direct_bleed_rows'] ?? [] as $dbRow) {
        $code = (string)$dbRow['issue_code'];
        $consTxt = $matchConsForCode($code);
        $tot = (float)$dbRow['total_amount'];
        $paid = (float)$dbRow['paid_amount'];
        $due = (float)$dbRow['balance_amount'];
        $parsedBags = bbms_format_group_bag_structured($dbRow['bags_list'] ?? '');
        $rows[] = [
            'sort_dt' => $dbRow['issue_datetime'],
            'type' => 'BLEED',
            'badge_cls' => 'bg-warning-subtle text-dark border border-warning-subtle',
            'type_label' => 'Direct Bleed',
            'ref' => $dbRow['voucher_number'] ?: $code,
            'sub_ref' => $code,
            'party' => $dbRow['patient_name'],
            'party_sub' => $dbRow['hospital_name'],
            'bag_detail' => bbms_format_bags_list($dbRow['bags_list'] ?? ''),
            'group_display' => $parsedBags['group_display'],
            'bag_display' => $parsedBags['bag_display'],
            'donor' => $dbRow['donor_names'] ?: '—',
            'consumables' => $consTxt !== '' ? $consTxt : '—',
            'amount_total' => $tot,
            'amount_paid' => $paid,
            'amount_due' => $due,
            'pay_mode' => $dbRow['inv_status'] ?? 'Paid',
            'staff' => $dbRow['staff_name'] ?? 'Staff',
        ];
    }

    // Pre-match Bulk Stock Purchase expenses with their Purchase In bags so Shift Sheet shows ONE clean row instead of N+1 rows
    $mergedPurchaseUnitIds = [];
    $purchaseBagsByExpId = [];
    $stockInAll = $summary['stock_in_rows'] ?? [];
    foreach ($summary['expense_rows'] ?? [] as $ex) {
        $exId = (int)($ex['id'] ?? 0);
        if (!in_array((string)($ex['category'] ?? ''), ['Blood Bags Purchase', 'Blood Stock Purchase'], true)) {
            continue;
        }
        $vNorm = strtolower(trim(preg_replace('/\s+/', ' ', (string)($ex['vendor_name'] ?? ''))));
        if ($vNorm === '') {
            continue;
        }
        $exTs = (int)strtotime((string)($ex['created_at'] ?: $ex['expense_date']));
        $expectedQty = 0;
        if (preg_match('/Purchased\s+(\d+)\s+blood bag/i', (string)($ex['description'] ?? ''), $qm)) {
            $expectedQty = (int)$qm[1];
        }
        $matched = [];
        foreach ($stockInAll as $si) {
            $siId = (int)$si['id'];
            if (isset($mergedPurchaseUnitIds[$siId])) {
                continue;
            }
            $isSep = (($si['donation_type'] ?? '') === 'Separation Only' || stripos((string)$si['notes'], 'Separation Only') !== false);
            if ($isSep || ($si['donor_type'] ?? '') !== 'External Purchase') {
                continue;
            }
            $siNorm = strtolower(trim(preg_replace('/\s+/', ' ', (string)($si['source_name'] ?? ''))));
            if ($siNorm !== $vNorm) {
                continue;
            }
            $siTs = (int)strtotime((string)($si['created_at'] ?: $si['collection_datetime']));
            $rawBarcode = (string)($si['barcode'] ?? '');
            $hasBarcodeInDesc = ($rawBarcode !== '' && !str_starts_with($rawBarcode, 'NOBAG-') && stripos((string)($ex['description'] ?? ''), $rawBarcode) !== false);
            if ($hasBarcodeInDesc || abs($siTs - $exTs) <= 30) {
                $matched[] = $si;
                if ($expectedQty > 0 && count($matched) >= $expectedQty) {
                    break;
                }
            }
        }
        if (!empty($matched)) {
            foreach ($matched as $mSi) {
                $mergedPurchaseUnitIds[(int)$mSi['id']] = true;
            }
            $purchaseBagsByExpId[$exId] = $matched;
        }
    }

    // Render Approved Pending Stock Purchases (grouped by purchase/approval batch -> ONE clean Purchase In row on approval date!)
    foreach ($summary['approved_pending_purchases'] ?? [] as $apg) {
        $apUnits = $apg['units'] ?? [];
        if (empty($apUnits)) {
            continue;
        }
        $ex = $apg['expense'] ?? null;
        $allocAmt = (float)($apg['alloc_amount'] ?? 0.0);
        $latestApprovedAt = '';
        $bagParts = [];
        $grpSummary = [];
        $supName = (string)($ex['vendor_name'] ?? '');
        $staffName = 'Staff';
        foreach ($apUnits as $mb) {
            $mergedPurchaseUnitIds[(int)$mb['id']] = true;
            if ($supName === '') {
                $supName = (string)($mb['source_name'] ?? 'Supplier');
            }
            if (!empty($mb['approved_at']) && strcmp((string)$mb['approved_at'], $latestApprovedAt) > 0) {
                $latestApprovedAt = (string)$mb['approved_at'];
            }
            if (!empty($mb['staff_name'])) {
                $staffName = (string)$mb['staff_name'];
            }
            $mBg = format_blood_group($mb['confirmed_blood_group'] ?: $mb['initial_blood_group']);
            $mComp = $mb['comp_short'] ?? 'WB';
            $mExp = format_date($mb['expiry_date']);
            $mDispBag = bbms_display_bag_no((string)($mb['barcode'] ?? ''));
            $key = $mBg . '|' . $mComp . '|' . $mExp;
            $grpSummary[$key] = ($grpSummary[$key] ?? 0) + 1;
            if ($mDispBag !== '') {
                $bagParts[] = $mDispBag . ' (' . $mBg . ')';
            }
        }
        $summaryTextParts = [];
        $groupDispParts = [];
        foreach ($grpSummary as $gKey => $cnt) {
            [$gBg, $gComp, $gExp] = explode('|', $gKey);
            $summaryTextParts[] = $gBg . ($cnt > 1 ? " x{$cnt}" : '') . " ({$gComp}) • Exp {$gExp}";
            $groupDispParts[] = $gBg . ' (' . $cnt . ' ' . bbms_comp_full_label($gComp) . ')';
        }
        $bagDetailStr = implode('; ', $summaryTextParts);
        if (!empty($bagParts)) {
            $bagDetailStr .= ' [' . implode(', ', $bagParts) . ']';
        }
        $pm = $ex ? (string)$ex['payment_method'] : 'Approved';
        $isDue = $ex && stripos($pm, 'Due') !== false;
        $refDisp = $ex ? (string)$ex['expense_code'] : ((count($apUnits) === 1 ? (bbms_display_bag_no((string)$apUnits[0]['barcode']) ?: 'Approved') : (count($apUnits) . ' Bags')));
        $rows[] = [
            'sort_dt' => $latestApprovedAt !== '' ? $latestApprovedAt : (string)($apUnits[0]['created_at'] ?? date('Y-m-d H:i:s')),
            'type' => 'IN',
            'badge_cls' => 'bg-primary-subtle text-primary border border-primary-subtle',
            'type_label' => 'Purchase In',
            'ref' => $refDisp,
            'sub_ref' => $ex ? (string)$ex['category'] : 'Approved from Pending',
            'party' => $supName ?: 'Supplier',
            'party_sub' => 'Approved → Ready • ' . count($apUnits) . ' Bag(s)',
            'bag_detail' => $bagDetailStr,
            'group_display' => implode(', ', $groupDispParts),
            'bag_display' => !empty($bagParts) ? 'Bag #: ' . implode(', ', $bagParts) : '',
            'donor' => $supName ?: 'Supplier',
            'consumables' => '—',
            'amount_total' => $allocAmt,
            'amount_paid' => ($ex && !$isDue) ? $allocAmt : 0.0,
            'amount_due' => ($ex && $isDue) ? $allocAmt : 0.0,
            'pay_mode' => $pm,
            'staff' => $ex ? (string)($ex['staff_name'] ?: $staffName) : $staffName,
        ];
    }

    $standalonePurchGroups = [];
    foreach ($summary['stock_in_rows'] ?? [] as $si) {
        if (!empty($mergedPurchaseUnitIds[(int)$si['id']])) {
            continue; // Consolidated into its Blood Bags Purchase row below
        }
        $isSep = (($si['donation_type'] ?? '') === 'Separation Only' || stripos((string)$si['notes'], 'Separation Only') !== false);
        if ($isSep) {
            continue; // Separation units are summarized in the single Separation Only row below
        }
        $bg = $si['confirmed_blood_group'] ?: $si['initial_blood_group'];
        $bag = bbms_display_bag_no($si['barcode']) ?: '—';
        $isPurch = ($si['donor_type'] === 'External Purchase');
        $wasApprovedFromPending = !empty($si['approved_at']);

        // Group standalone External Purchase bags by Supplier + Minute (e.g. 4 O+ WB added at 09:14 AM -> 1 row)
        if ($isPurch && !$wasApprovedFromPending) {
            $sortDt = (string)($si['created_at'] ?: $si['collection_datetime']);
            $grpKey = strtolower(trim(preg_replace('/\s+/', ' ', (string)$si['source_name'])))
                . '|' . substr($sortDt, 0, 16)
                . '|' . strtolower(trim((string)($si['staff_name'] ?? 'Staff')));
            $standalonePurchGroups[$grpKey][] = $si;
            continue;
        }

        $lbl = $wasApprovedFromPending ? 'Approved → Ready' : ($isPurch ? 'Purchase In' : 'Donation In');
        $rows[] = [
            'sort_dt' => $wasApprovedFromPending ? $si['approved_at'] : ($si['created_at'] ?: $si['collection_datetime']),
            'type' => 'IN',
            'badge_cls' => $wasApprovedFromPending
                ? 'bg-success-subtle text-success border border-success-subtle'
                : 'bg-primary-subtle text-primary border border-primary-subtle',
            'type_label' => $lbl,
            'ref' => $bag,
            'sub_ref' => $si['comp_short'] ?? 'WB',
            'party' => $si['source_name'],
            'party_sub' => $wasApprovedFromPending ? 'Approved from Side/Pending Stock' : ($isPurch ? 'Supplier Purchase' : ($si['linked_patient_name'] ? 'For: ' . $si['linked_patient_name'] : 'Donor Collection')),
            'bag_detail' => format_blood_group($bg) . ' (' . ($si['comp_short'] ?? 'WB') . ') • Exp ' . format_date($si['expiry_date']),
            'group_display' => format_blood_group($bg) . ' (1 ' . bbms_comp_full_label($si['comp_short'] ?? 'WB') . ')',
            'bag_display' => ($bag !== '—' ? 'Bag #: ' . $bag . ' • ' : '') . 'Exp ' . format_date($si['expiry_date']),
            'donor' => $si['source_name'],
            'consumables' => '—',
            'amount_total' => 0.0,
            'amount_paid' => 0.0,
            'amount_due' => 0.0,
            'pay_mode' => $si['inventory_status'],
            'staff' => $si['staff_name'] ?? 'Staff',
        ];
    }

    foreach ($standalonePurchGroups as $pUnits) {
        $first = $pUnits[0];
        $cnt = count($pUnits);
        $compCounts = [];
        $shortCounts = [];
        $bagList = [];
        $expDates = [];
        $statuses = [];
        foreach ($pUnits as $pu) {
            $pBg = $pu['confirmed_blood_group'] ?: $pu['initial_blood_group'];
            $cShort = $pu['comp_short'] ?? 'WB';
            $fullLbl = format_blood_group($pBg) . ' ' . bbms_comp_full_label($cShort);
            $shortLbl = format_blood_group($pBg) . ' (' . $cShort . ')';
            $compCounts[$fullLbl] = ($compCounts[$fullLbl] ?? 0) + 1;
            $shortCounts[$shortLbl] = ($shortCounts[$shortLbl] ?? 0) + 1;
            $bNo = bbms_display_bag_no($pu['barcode']);
            if ($bNo !== '') {
                $bagList[] = $bNo;
            }
            if (!empty($pu['expiry_date'])) {
                $expDates[format_date($pu['expiry_date'])] = true;
            }
            if (!empty($pu['inventory_status'])) {
                $statuses[$pu['inventory_status']] = true;
            }
        }
        $grpParts = [];
        foreach ($compCounts as $lbl => $n) {
            $grpParts[] = $n . ' ' . $lbl;
        }
        $shortParts = [];
        foreach ($shortCounts as $lbl => $n) {
            $shortParts[] = $n . ' ' . $lbl;
        }
        $expText = !empty($expDates) ? 'Exp ' . implode(', ', array_keys($expDates)) : '';
        $bagDisp = (!empty($bagList) ? 'Bag #: ' . implode(', ', $bagList) . ($expText !== '' ? ' • ' : '') : '') . $expText;
        $rows[] = [
            'sort_dt' => $first['created_at'] ?: $first['collection_datetime'],
            'type' => 'IN',
            'badge_cls' => 'bg-primary-subtle text-primary border border-primary-subtle',
            'type_label' => 'Purchase In',
            'ref' => $cnt === 1 ? (bbms_display_bag_no($first['barcode']) ?: '—') : ($cnt . ' Bags'),
            'sub_ref' => $cnt === 1 ? ($first['comp_short'] ?? 'WB') : 'Batch',
            'party' => $first['source_name'],
            'party_sub' => 'Supplier Purchase' . ($cnt > 1 ? ' • ' . $cnt . ' Bag(s)' : ''),
            'bag_detail' => implode(', ', $shortParts) . ($expText !== '' ? ' • ' . $expText : ''),
            'group_display' => implode(', ', $grpParts),
            'bag_display' => $bagDisp,
            'donor' => $first['source_name'],
            'consumables' => '—',
            'amount_total' => 0.0,
            'amount_paid' => 0.0,
            'amount_due' => 0.0,
            'pay_mode' => implode(', ', array_keys($statuses)),
            'staff' => $first['staff_name'] ?? 'Staff',
        ];
    }

    foreach ($summary['pending_in_rows'] ?? [] as $pi) {
        $pBg = $pi['confirmed_blood_group'] ?: $pi['initial_blood_group'];
        $pBag = bbms_display_bag_no($pi['barcode']) ?: '—';
        $rows[] = [
            'sort_dt' => $pi['pending_at'] ?: ($pi['created_at'] ?: $pi['collection_datetime']),
            'type' => 'PEND',
            'badge_cls' => 'bg-warning-subtle text-dark border border-warning',
            'type_label' => 'Side / Pending',
            'ref' => $pBag,
            'sub_ref' => $pi['comp_short'] ?? 'WB',
            'party' => $pi['source_name'],
            'party_sub' => 'Side / Pending Stock (Not in Ready)',
            'bag_detail' => format_blood_group($pBg) . ' (' . ($pi['comp_short'] ?? 'WB') . ') • Exp ' . format_date($pi['expiry_date']),
            'group_display' => format_blood_group($pBg) . ' (1 ' . bbms_comp_full_label($pi['comp_short'] ?? 'WB') . ')',
            'bag_display' => ($pBag !== '—' ? 'Bag #: ' . $pBag : ''),
            'donor' => $pi['source_name'],
            'consumables' => '—',
            'amount_total' => 0.0,
            'amount_paid' => 0.0,
            'amount_due' => 0.0,
            'pay_mode' => 'Pending (' . ($pi['inventory_status'] ?: 'Hold') . ')',
            'staff' => $pi['staff_name'] ?? 'Staff',
        ];
    }

    foreach ($summary['return_rows'] ?? [] as $rr) {
        $rBag = bbms_display_bag_no((string)$rr['barcode']) ?: '—';
        $rBg = (string)$rr['blood_group'];
        $rows[] = [
            'sort_dt' => $rr['transaction_at'],
            'type' => 'RET',
            'badge_cls' => 'bg-warning text-dark border border-warning',
            'type_label' => 'Return (+1)',
            'ref' => $rr['reference_code'] ?: $rBag,
            'sub_ref' => $rr['comp_short'] ?? 'WB',
            'party' => 'Issue Returned / Cancelled',
            'party_sub' => (string)($rr['reason'] ?: 'Bag restored to Available Ready Stock'),
            'bag_detail' => format_blood_group($rBg) . ' (' . ($rr['comp_short'] ?? 'WB') . ') • Bag: ' . $rBag,
            'group_display' => format_blood_group($rBg) . ' (1 ' . bbms_comp_full_label($rr['comp_short'] ?? 'WB') . ')',
            'bag_display' => $rBag !== '—' ? 'Bag #: ' . $rBag : '',
            'donor' => !empty($rr['donor_name']) ? (string)$rr['donor_name'] : '—',
            'consumables' => '—',
            'amount_total' => 0.0,
            'amount_paid' => 0.0,
            'amount_due' => 0.0,
            'pay_mode' => 'Restored',
            'staff' => $rr['staff_name'] ?? 'Staff',
        ];
    }

    foreach ($summary['discard_rows'] ?? [] as $dr) {
        $dBag = bbms_display_bag_no((string)$dr['barcode']) ?: '—';
        $dBg = (string)$dr['blood_group'];
        $rows[] = [
            'sort_dt' => $dr['transaction_at'],
            'type' => 'DSC',
            'badge_cls' => 'bg-dark text-white',
            'type_label' => 'Discard (-)',
            'ref' => $dr['reference_code'] ?: $dBag,
            'sub_ref' => $dr['comp_short'] ?? 'WB',
            'party' => 'Stock Discard',
            'party_sub' => (string)($dr['reason'] ?: 'Discarded from Ready Stock'),
            'bag_detail' => format_blood_group($dBg) . ' (' . ($dr['comp_short'] ?? 'WB') . ') • Bag: ' . $dBag,
            'group_display' => format_blood_group($dBg) . ' (1 ' . bbms_comp_full_label($dr['comp_short'] ?? 'WB') . ')',
            'bag_display' => $dBag !== '—' ? 'Bag #: ' . $dBag : '',
            'donor' => !empty($dr['donor_name']) ? (string)$dr['donor_name'] : '—',
            'consumables' => '—',
            'amount_total' => 0.0,
            'amount_paid' => 0.0,
            'amount_due' => 0.0,
            'pay_mode' => 'Discarded',
            'staff' => $dr['staff_name'] ?? 'Staff',
        ];
    }

    $expOnDateList = $summary['expired_on_date_rows'] ?? [];
    if (!empty($expOnDateList)) {
        $expGrpParts = [];
        $expBagNos = [];
        $expDonors = [];
        $expByKey = [];
        foreach ($expOnDateList as $eu) {
            $eBg = $eu['confirmed_blood_group'] ?: $eu['initial_blood_group'];
            $eComp = $eu['comp_short'] ?? 'WB';
            $ek = $eBg . '|' . $eComp;
            $expByKey[$ek] = ($expByKey[$ek] ?? 0) + 1;
            $eb = bbms_display_bag_no((string)($eu['barcode'] ?? ''));
            if ($eb !== '') $expBagNos[] = $eb;
            if (!empty($eu['source_name'])) $expDonors[(string)$eu['source_name']] = true;
        }
        foreach ($expByKey as $ek => $ec) {
            [$eBg, $eComp] = explode('|', $ek);
            $expGrpParts[] = format_blood_group($eBg) . ' (' . $ec . ' ' . bbms_comp_full_label($eComp) . ')';
        }
        $rows[] = [
            'sort_dt' => $summary['until_dt'] ?: ($summary['date'] . ' 23:59:59'),
            'type' => 'DSC',
            'badge_cls' => 'bg-danger text-white',
            'type_label' => 'Expired (-)',
            'ref' => count($expOnDateList) . ' Bag(s)',
            'sub_ref' => 'Expired',
            'party' => 'Expired in Stock',
            'party_sub' => 'Expiry Date Reached — Extend or Discard',
            'bag_detail' => implode(', ', $expGrpParts),
            'group_display' => implode(', ', $expGrpParts),
            'bag_display' => !empty($expBagNos) ? 'Bag #: ' . implode(', ', array_slice($expBagNos, 0, 8)) : '',
            'donor' => !empty($expDonors) ? implode(', ', array_slice(array_keys($expDonors), 0, 3)) : '—',
            'consumables' => '—',
            'amount_total' => 0.0,
            'amount_paid' => 0.0,
            'amount_due' => 0.0,
            'pay_mode' => 'Expired',
            'staff' => 'System',
        ];
    }

    foreach ($sepRowsList as $sp) {
        $spIssId = (int)($sp['issue_id'] ?? 0);
        $meta = $spIssId > 0 ? ($sepIssueMeta[$spIssId] ?? null) : null;
        $issComps = trim((string)($sp['issued_components'] ?? ''));
        $resComps = trim((string)($sp['reserved_components'] ?? ''));
        $detailParts = [];
        if ($issComps !== '') {
            $detailParts[] = 'Issued: ' . $issComps;
        }
        if ($resComps !== '') {
            $detailParts[] = 'Reserved (+Stock): ' . $resComps;
        }
        if (empty($detailParts)) {
            $detailParts[] = 'Component Separation';
        }
        $bgText = !empty($sp['blood_group']) ? format_blood_group($sp['blood_group']) : 'General / FFP';
        $consTxt = ($meta && !empty($meta['issue_code'])) ? $matchConsForCode((string)$meta['issue_code']) : '';

        $fee = (float)$sp['fee_amount'];
        $isDueSep = (stripos((string)$sp['payment_method'], 'Due') !== false);
        if ($meta && ((float)$meta['total_amount'] > 0 || (float)$meta['paid_amount'] > 0)) {
            $amtTotal = (float)$meta['total_amount'];
            $amtPaid = (float)$meta['paid_amount'];
            $amtDue = (float)$meta['balance_amount'];
            $payStatLbl = (string)($meta['inv_status'] ?: $sp['payment_method']);
        } else {
            $amtTotal = $fee;
            $amtPaid = $isDueSep ? 0.0 : $fee;
            $amtDue = $isDueSep ? $fee : 0.0;
            $payStatLbl = (string)$sp['payment_method'];
        }

        $refMain = ($meta && !empty($meta['voucher_number'])) ? (string)$meta['voucher_number'] : (string)$sp['sep_code'];
        $refSub = (string)$sp['sep_code'] . (($meta && !empty($meta['issue_code']) && $meta['issue_code'] !== $refMain) ? ' • ' . $meta['issue_code'] : '');

        $rows[] = [
            'sort_dt' => $sp['created_at'],
            'type' => 'SEP',
            'badge_cls' => 'bg-info-subtle text-dark border border-info-subtle',
            'type_label' => 'Separation Only',
            'ref' => $refMain,
            'sub_ref' => $refSub,
            'party' => $sp['hospital_name'],
            'party_sub' => 'Separation Service' . (!empty($sp['patient_name']) ? ' • Pt: ' . $sp['patient_name'] : '') . ' • Qty: ' . (int)$sp['quantity'] . (!empty($sp['remarks']) ? ' • ' . $sp['remarks'] : ''),
            'bag_detail' => $bgText . ' | ' . implode(' • ', $detailParts),
            'group_display' => $bgText . ' (' . (int)$sp['quantity'] . ' Separation)',
            'bag_display' => implode(' • ', $detailParts),
            'donor' => 'Separation Service',
            'consumables' => $consTxt !== '' ? $consTxt : '—',
            'amount_total' => $amtTotal,
            'amount_paid' => $amtPaid,
            'amount_due' => $amtDue,
            'pay_mode' => $payStatLbl,
            'staff' => $sp['staff_name'] ?? 'Staff',
        ];
    }

    foreach ($summary['expense_rows'] ?? [] as $ex) {
        $exId = (int)($ex['id'] ?? 0);
        $pm = (string)$ex['payment_method'];
        $isDue = stripos($pm, 'Due') !== false;
        $matchedBags = $purchaseBagsByExpId[$exId] ?? [];
        if (!empty($matchedBags)) {
            $bagParts = [];
            $grpSummary = [];
            foreach ($matchedBags as $mb) {
                $mBg = format_blood_group($mb['confirmed_blood_group'] ?: $mb['initial_blood_group']);
                $mComp = $mb['comp_short'] ?? 'WB';
                $mExp = format_date($mb['expiry_date']);
                $mDispBag = bbms_display_bag_no((string)($mb['barcode'] ?? ''));
                $key = $mBg . '|' . $mComp . '|' . $mExp;
                $grpSummary[$key] = ($grpSummary[$key] ?? 0) + 1;
                if ($mDispBag !== '') {
                    $bagParts[] = $mDispBag . ' (' . $mBg . ')';
                }
            }
            $summaryTextParts = [];
            $groupDispParts = [];
            foreach ($grpSummary as $gKey => $cnt) {
                [$gBg, $gComp, $gExp] = explode('|', $gKey);
                $summaryTextParts[] = $gBg . ($cnt > 1 ? " x{$cnt}" : '') . " ({$gComp}) • Exp {$gExp}";
                $groupDispParts[] = $gBg . ' (' . $cnt . ' ' . bbms_comp_full_label($gComp) . ')';
            }
            $bagDetailStr = implode('; ', $summaryTextParts);
            if (!empty($bagParts)) {
                $bagDetailStr .= ' [' . implode(', ', $bagParts) . ']';
            }
            $rows[] = [
                'sort_dt' => $ex['created_at'],
                'type' => 'IN',
                'badge_cls' => 'bg-primary-subtle text-primary border border-primary-subtle',
                'type_label' => 'Purchase In',
                'ref' => $ex['expense_code'],
                'sub_ref' => $ex['category'],
                'party' => $ex['vendor_name'] ?: $ex['category'],
                'party_sub' => 'Supplier Purchase • ' . count($matchedBags) . ' Bag(s)',
                'bag_detail' => $bagDetailStr,
                'group_display' => implode(', ', $groupDispParts),
                'bag_display' => !empty($bagParts) ? 'Bag #: ' . implode(', ', $bagParts) : '',
                'donor' => $ex['vendor_name'] ?: 'Supplier',
                'consumables' => '—',
                'amount_total' => (float)$ex['amount'],
                'amount_paid' => $isDue ? 0.0 : (float)$ex['amount'],
                'amount_due' => $isDue ? (float)$ex['amount'] : 0.0,
                'pay_mode' => $pm,
                'staff' => $ex['staff_name'] ?? 'Staff',
            ];
            continue;
        }
        $rows[] = [
            'sort_dt' => $ex['created_at'],
            'type' => 'EXP',
            'badge_cls' => 'bg-secondary-subtle text-dark border',
            'type_label' => $ex['category'] === 'Daily Expense' ? 'Daily Exp' : 'Expense',
            'ref' => $ex['expense_code'],
            'sub_ref' => $ex['category'],
            'party' => $ex['vendor_name'] ?: $ex['category'],
            'party_sub' => (string)$ex['category'],
            'bag_detail' => (string)$ex['description'],
            'donor' => '—',
            'consumables' => '—',
            'amount_total' => (float)$ex['amount'],
            'amount_paid' => $isDue ? 0.0 : (float)$ex['amount'],
            'amount_due' => $isDue ? (float)$ex['amount'] : 0.0,
            'pay_mode' => $pm,
            'staff' => $ex['staff_name'] ?? 'Staff',
        ];
    }

    foreach ($allConsMovs as $cm) {
        if (!empty($consumedConsIds[(int)$cm['id']])) {
            continue;
        }
        $chg = (int)$cm['qty_change'];
        $rows[] = [
            'sort_dt' => $cm['created_at'],
            'type' => 'CONS',
            'badge_cls' => 'bg-light text-dark border',
            'type_label' => 'Consumable',
            'ref' => $cm['movement_type'],
            'sub_ref' => '',
            'party' => $cm['item_name'],
            'party_sub' => (string)($cm['notes'] ?: ''),
            'bag_detail' => ($chg >= 0 ? '+' : '') . $chg . ' ' . $cm['unit_label'] . ' (After: ' . (int)$cm['qty_after'] . ')',
            'donor' => '—',
            'consumables' => $cm['item_name'] . ' ' . ($chg >= 0 ? '+' : '') . $chg,
            'amount_total' => 0.0,
            'amount_paid' => 0.0,
            'amount_due' => 0.0,
            'pay_mode' => $cm['movement_type'],
            'staff' => $cm['staff_name'] ?? 'Staff',
        ];
    }

    foreach ($summary['payment_rows'] ?? [] as $py) {
        $pyIssueId = (int)($py['issue_id'] ?? 0);
        if ($pyIssueId > 0 && isset($issuedIssueIds[$pyIssueId])) {
            continue;
        }
        $amt = (float)$py['amount'];
        $isRef = !empty($py['is_refund']);
        $rows[] = [
            'sort_dt' => $py['created_at'],
            'type' => 'RCPT',
            'badge_cls' => $isRef ? 'bg-danger-subtle text-danger border border-danger-subtle' : 'bg-success-subtle text-success border border-success-subtle',
            'type_label' => $isRef ? 'Refund' : 'Due Receive',
            'ref' => $py['receipt_number'],
            'sub_ref' => (string)($py['invoice_number'] ?? ''),
            'party' => (string)($py['patient_name'] ?: ($py['hospital_name'] ?: 'Party')),
            'party_sub' => (string)($py['hospital_name'] ?: '') . (!empty($py['notes']) ? ' • ' . $py['notes'] : ''),
            'bag_detail' => $py['payment_type'] . ' (' . $py['payment_method'] . ')',
            'donor' => '—',
            'consumables' => '—',
            'amount_total' => $amt,
            'amount_paid' => $isRef ? -$amt : $amt,
            'amount_due' => 0.0,
            'pay_mode' => $py['payment_method'],
            'staff' => $py['staff_name'] ?? 'Staff',
        ];
    }

    usort($rows, fn($a, $b) => strcmp((string)$a['sort_dt'], (string)$b['sort_dt']));
    return $rows;
}

/**
 * Auto-ensure the Pure Ledger Voucher table (`party_ledger_vouchers`) exists.
 * Stores separate Payable Payment Vouchers (PV-...) and Receivable Receipt Vouchers (RV-...)
 * so original purchase/sale bills remain permanently fixed and untouched.
 */
function bbms_ensure_ledger_vouchers_table(): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }
    db()->query(
        "CREATE TABLE IF NOT EXISTS `party_ledger_vouchers` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `voucher_code` VARCHAR(40) NOT NULL UNIQUE,
            `ledger_side` ENUM('payable','receivable') NOT NULL,
            `party_scope` ENUM('supplier','hospital','patient','buyer') NOT NULL,
            `party_key` VARCHAR(190) NOT NULL,
            `party_name` VARCHAR(190) NOT NULL,
            `hospital_id` INT UNSIGNED DEFAULT NULL,
            `voucher_date` DATE NOT NULL,
            `payment_method` VARCHAR(60) NOT NULL DEFAULT 'Cash',
            `amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `reference_no` VARCHAR(100) DEFAULT NULL,
            `notes` VARCHAR(500) DEFAULT NULL,
            `status` ENUM('Active','Voided') NOT NULL DEFAULT 'Active',
            `created_by` INT UNSIGNED DEFAULT NULL,
            `voided_by` INT UNSIGNED DEFAULT NULL,
            `voided_at` DATETIME DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_plv_side_key` (`ledger_side`, `party_key`, `status`),
            INDEX `idx_plv_date` (`voucher_date`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ensured = true;
}

function bbms_fetch_active_ledger_vouchers(?string $ledgerSide = null): array
{
    bbms_ensure_ledger_vouchers_table();
    if ($ledgerSide !== null && in_array($ledgerSide, ['payable', 'receivable'], true)) {
        return db_fetch_all(
            "SELECT * FROM party_ledger_vouchers WHERE status = 'Active' AND ledger_side = ? ORDER BY voucher_date ASC, id ASC",
            [$ledgerSide],
            's'
        );
    }
    return db_fetch_all(
        "SELECT * FROM party_ledger_vouchers WHERE status = 'Active' ORDER BY voucher_date ASC, id ASC"
    );
}

function bbms_record_ledger_voucher(
    string $ledgerSide,
    string $partyScope,
    string $partyKey,
    string $partyName,
    ?int $hospitalId,
    float $amount,
    string $paymentMethod,
    string $voucherDate,
    string $referenceNo,
    string $notes,
    int $uid
): array {
    bbms_ensure_ledger_vouchers_table();
    if (!in_array($ledgerSide, ['payable', 'receivable'], true)) {
        throw new RuntimeException('Invalid ledger side.');
    }
    if (!in_array($partyScope, ['supplier', 'hospital', 'patient', 'buyer'], true)) {
        throw new RuntimeException('Invalid party scope.');
    }
    $amount = round($amount, 2);
    if ($amount <= 0) {
        throw new RuntimeException('Voucher amount must be greater than zero.');
    }
    $cleanMethod = trim($paymentMethod) !== '' ? trim($paymentMethod) : 'Cash';
    if (stripos($cleanMethod, 'Due') !== false) {
        $cleanMethod = 'Cash';
    }
    $parsedDate = bbms_parse_date($voucherDate, date('Y-m-d')) ?: date('Y-m-d');
    $prefix = ($ledgerSide === 'payable') ? 'PV' : 'RV';
    $year = substr($parsedDate, 0, 4);
    $seq = (int)db_fetch_val("SELECT COUNT(*) FROM party_ledger_vouchers WHERE voucher_code LIKE ?", ["{$prefix}-{$year}-%"], 's') + 1;
    $code = sprintf('%s-%s-%06d', $prefix, $year, $seq);
    while ((int)db_fetch_val("SELECT COUNT(*) FROM party_ledger_vouchers WHERE voucher_code = ?", [$code], 's') > 0) {
        $seq++;
        $code = sprintf('%s-%s-%06d', $prefix, $year, $seq);
    }

    $id = db_insert(
        "INSERT INTO party_ledger_vouchers
         (voucher_code, ledger_side, party_scope, party_key, party_name, hospital_id, voucher_date, payment_method, amount, reference_no, notes, status, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?)",
        [
            $code,
            $ledgerSide,
            $partyScope,
            mb_substr(trim($partyKey), 0, 190),
            mb_substr(trim($partyName), 0, 190),
            ($hospitalId && $hospitalId > 0) ? $hospitalId : null,
            $parsedDate,
            mb_substr($cleanMethod, 0, 60),
            $amount,
            $referenceNo !== '' ? mb_substr(trim($referenceNo), 0, 100) : null,
            $notes !== '' ? mb_substr(trim($notes), 0, 500) : null,
            $uid > 0 ? $uid : null,
        ]
    );

    audit_log(
        $ledgerSide === 'payable' ? 'LEDGER_PAYMENT_VOUCHER_CREATED' : 'LEDGER_RECEIPT_VOUCHER_CREATED',
        'finance',
        $id,
        $code,
        null,
        [
            'party_scope' => $partyScope,
            'party_name' => $partyName,
            'amount' => $amount,
            'method' => $cleanMethod,
            'date' => $parsedDate,
            'note' => $notes,
        ]
    );

    return db_fetch_one("SELECT * FROM party_ledger_vouchers WHERE id = ?", [$id], 'i') ?: ['id' => $id, 'voucher_code' => $code, 'amount' => $amount];
}

function bbms_void_ledger_voucher(int $voucherId, int $uid): array
{
    bbms_ensure_ledger_vouchers_table();
    $row = db_fetch_one("SELECT * FROM party_ledger_vouchers WHERE id = ? AND status = 'Active'", [$voucherId], 'i');
    if (!$row) {
        throw new RuntimeException('Voucher not found or already reversed.');
    }
    db_exec(
        "UPDATE party_ledger_vouchers SET status = 'Voided', voided_by = ?, voided_at = NOW() WHERE id = ?",
        [$uid, $voucherId],
        'ii'
    );
    audit_log('LEDGER_VOUCHER_VOIDED', 'finance', $voucherId, (string)$row['voucher_code'], [
        'ledger_side' => $row['ledger_side'],
        'party_name' => $row['party_name'],
        'amount' => $row['amount'],
    ], ['status' => 'Voided']);
    return $row;
}

function bbms_get_supplier_khatas(): array
{
    $allPurchaseExpenses = db_fetch_all(
        "SELECT * FROM expenses
         WHERE is_deleted = 0 AND status != 'Voided'
           AND (
               category IN ('Blood Stock Purchase', 'Blood Bags Purchase', 'Consumables Purchase', 'Party Khata Payable')
               OR payment_method LIKE '%Due%'
           )
         ORDER BY expense_date DESC, id DESC"
    );
    $supplierGroups = [];
    foreach ($allPurchaseExpenses as $ex) {
        $vName = trim((string)($ex['vendor_name'] ?: 'General Supplier'));
        $vKey = strtolower(preg_replace('/\s+/', ' ', $vName));
        if (!isset($supplierGroups[$vKey])) {
            $supplierGroups[$vKey] = [
                'key' => $vName,
                'name' => $vName,
                'bill_count' => 0,
                'due_count' => 0,
                'total_amount' => 0.0,
                'paid_amount' => 0.0,
                'due_amount' => 0.0,
                'voucher_paid_amount' => 0.0,
                'last_date' => $ex['expense_date'],
                'expenses' => [],
                'vouchers' => [],
            ];
        }
        $sg = &$supplierGroups[$vKey];
        $isDue = stripos((string)$ex['payment_method'], 'Due') !== false;
        $amt = (float)$ex['amount'];
        $sg['bill_count']++;
        $sg['total_amount'] += $amt;
        if ($isDue) {
            $sg['due_count']++;
            $sg['due_amount'] += $amt;
        } else {
            $sg['paid_amount'] += $amt;
        }
        if ($ex['expense_date'] > $sg['last_date']) {
            $sg['last_date'] = $ex['expense_date'];
        }
        $sg['expenses'][] = $ex;
        unset($sg);
    }

    // Apply separate Pure Ledger Payment Vouchers (PV-...) without modifying original purchase bills
    $payVouchers = bbms_fetch_active_ledger_vouchers('payable');
    foreach ($payVouchers as $pv) {
        $pvName = trim((string)($pv['party_name'] ?: $pv['party_key']));
        $pvKey = strtolower(preg_replace('/\s+/', ' ', $pvName));
        if (!isset($supplierGroups[$pvKey])) {
            $supplierGroups[$pvKey] = [
                'key' => $pvName,
                'name' => $pvName,
                'bill_count' => 0,
                'due_count' => 0,
                'total_amount' => 0.0,
                'paid_amount' => 0.0,
                'due_amount' => 0.0,
                'voucher_paid_amount' => 0.0,
                'last_date' => $pv['voucher_date'],
                'expenses' => [],
                'vouchers' => [],
            ];
        }
        $sg = &$supplierGroups[$pvKey];
        $pAmt = (float)$pv['amount'];
        $sg['vouchers'][] = $pv;
        $sg['voucher_paid_amount'] = round($sg['voucher_paid_amount'] + $pAmt, 2);
        $sg['paid_amount'] = round($sg['paid_amount'] + $pAmt, 2);
        $sg['due_amount'] = max(0.0, round($sg['due_amount'] - $pAmt, 2));
        if (!empty($pv['voucher_date']) && (string)$pv['voucher_date'] > (string)$sg['last_date']) {
            $sg['last_date'] = (string)$pv['voucher_date'];
        }
        unset($sg);
    }

    foreach ($supplierGroups as &$sg) {
        if ((float)$sg['voucher_paid_amount'] > 0) {
            if ($sg['due_amount'] <= 0.009) {
                $sg['due_count'] = 0;
            } else {
                $expAsc = $sg['expenses'];
                usort($expAsc, static function (array $a, array $b): int {
                    return strcmp((string)$a['expense_date'], (string)$b['expense_date'])
                        ?: ((int)$a['id'] <=> (int)$b['id']);
                });
                $remPayCredit = (float)$sg['voucher_paid_amount'];
                $openExpCount = 0;
                foreach ($expAsc as $exRow) {
                    if (stripos((string)$exRow['payment_method'], 'Due') === false) {
                        continue;
                    }
                    $exAmt = round((float)$exRow['amount'], 2);
                    if ($remPayCredit >= $exAmt - 0.009) {
                        $remPayCredit = max(0.0, round($remPayCredit - $exAmt, 2));
                    } else {
                        $remPayCredit = 0.0;
                        $openExpCount++;
                    }
                }
                $sg['due_count'] = $openExpCount;
            }
        }
    }
    unset($sg);

    $list = array_values($supplierGroups);
    usort($list, fn($a, $b) => ($b['due_amount'] <=> $a['due_amount']) ?: strcmp($b['last_date'], $a['last_date']));
    return $list;
}

function bbms_get_unified_party_directory(bool $includeBuyers = true): array
{
    $hospitalKhatas = bbms_get_receivable_khatas('hospital', false);
    $buyerKhatas = $includeBuyers ? bbms_get_receivable_khatas('buyer', false) : [];
    $supplierKhatas = bbms_get_supplier_khatas();

    $norm = fn(string $s): string => strtolower(trim(preg_replace('/\s+/', ' ', $s)));
    $dir = [];

    $ensureEntry = function (string $name) use (&$dir, $norm): string {
        $clean = trim(preg_replace('/\s+/', ' ', $name));
        $nk = $norm($clean);
        if (!isset($dir[$nk])) {
            $dir[$nk] = [
                'norm_key' => $nk,
                'name' => $clean,
                'phone' => '',
                'categories' => [],
                'codes' => [],
                'hospital_id' => 0,
                'hospital_key' => '',
                'buyer_key' => '',
                'supplier_key' => '',
                'receivable_total' => 0.0,
                'receivable_paid' => 0.0,
                'receivable_due' => 0.0,
                'receivable_bills' => 0,
                'payable_total' => 0.0,
                'payable_paid' => 0.0,
                'payable_due' => 0.0,
                'payable_bills' => 0,
                'net_balance' => 0.0,
                'invoices' => [],
                'expenses' => [],
                'rec_vouchers' => [],
                'pay_vouchers' => [],
            ];
        }
        return $nk;
    };

    // 1. All registered Hospitals / Regular Parties
    foreach ($hospitalKhatas as $hk) {
        $nk = $ensureEntry($hk['name']);
        $p = &$dir[$nk];
        if (!in_array('Hospital / Party', $p['categories'], true)) {
            $p['categories'][] = 'Hospital / Party';
        }
        if ($p['phone'] === '' && $hk['phone'] !== '') {
            $p['phone'] = $hk['phone'];
        }
        foreach ($hk['codes'] as $c) {
            if ($c !== '' && !in_array($c, $p['codes'], true)) $p['codes'][] = $c;
        }
        $p['hospital_id'] = (int)$hk['hospital_id'];
        $p['hospital_key'] = (string)$hk['key'];
        $p['receivable_total'] = (float)$hk['total_amount'];
        $p['receivable_paid'] = (float)$hk['paid_amount'];
        $p['receivable_due'] = (float)$hk['balance_amount'];
        $p['receivable_bills'] = (int)$hk['bill_count'];
        $p['invoices'] = $hk['invoices'];
        $p['rec_vouchers'] = $hk['vouchers'] ?? [];
        unset($p);
    }

    // 2. Customer / Buyer Khatas (merge if same name, or add as individual party)
    foreach ($buyerKhatas as $bk) {
        $nk = $ensureEntry($bk['name']);
        $p = &$dir[$nk];
        if (!in_array('Buyer / Customer', $p['categories'], true)) {
            $p['categories'][] = 'Buyer / Customer';
        }
        if ($p['phone'] === '' && $bk['phone'] !== '') {
            $p['phone'] = $bk['phone'];
        }
        foreach ($bk['codes'] as $c) {
            if ($c !== '' && !in_array($c, $p['codes'], true)) $p['codes'][] = $c;
        }
        if ($p['buyer_key'] === '') {
            $p['buyer_key'] = (string)$bk['key'];
        }
        // Only overwrite receivable if this wasn't already populated by hospital-level ledger
        if ($p['hospital_key'] === '') {
            $p['receivable_total'] += (float)$bk['total_amount'];
            $p['receivable_paid'] += (float)$bk['paid_amount'];
            $p['receivable_due'] += (float)$bk['balance_amount'];
            $p['receivable_bills'] += (int)$bk['bill_count'];
            $p['invoices'] = array_merge($p['invoices'], $bk['invoices']);
            $p['rec_vouchers'] = array_merge($p['rec_vouchers'], $bk['vouchers'] ?? []);
        }
        unset($p);
    }

    // 3. Supplier Payable Khatas
    foreach ($supplierKhatas as $sk) {
        $nk = $ensureEntry($sk['name']);
        $p = &$dir[$nk];
        if (!in_array('Supplier', $p['categories'], true)) {
            $p['categories'][] = 'Supplier';
        }
        $p['supplier_key'] = (string)$sk['key'];
        $p['payable_total'] += (float)$sk['total_amount'];
        $p['payable_paid'] += (float)$sk['paid_amount'];
        $p['payable_due'] += (float)$sk['due_amount'];
        $p['payable_bills'] += (int)$sk['bill_count'];
        $p['expenses'] = array_merge($p['expenses'], $sk['expenses']);
        $p['pay_vouchers'] = array_merge($p['pay_vouchers'], $sk['vouchers'] ?? []);
        unset($p);
    }

    // 4. External purchase donors that have not had expenses yet
    $extDonors = db_fetch_all("SELECT full_name FROM donors WHERE is_deleted = 0 AND donor_type = 'External Purchase'");
    foreach ($extDonors as $ed) {
        $nk = $ensureEntry((string)$ed['full_name']);
        if (!in_array('Supplier', $dir[$nk]['categories'], true)) {
            $dir[$nk]['categories'][] = 'Supplier';
        }
        if ($dir[$nk]['supplier_key'] === '') {
            $dir[$nk]['supplier_key'] = trim((string)$ed['full_name']);
        }
    }

    $hiddenSet = array_flip(bbms_get_hidden_khata_parties());
    foreach ($dir as $nk => &$p) {
        $p['net_balance'] = round($p['receivable_due'] - $p['payable_due'], 2);
        if (isset($hiddenSet[$nk]) && $p['receivable_due'] <= 0.009 && $p['payable_due'] <= 0.009) {
            unset($dir[$nk]);
        }
    }
    unset($p);

    $list = array_values($dir);
    usort($list, function ($a, $b) {
        $aHas = ($a['receivable_due'] > 0.009 || $a['payable_due'] > 0.009) ? 1 : 0;
        $bHas = ($b['receivable_due'] > 0.009 || $b['payable_due'] > 0.009) ? 1 : 0;
        if ($aHas !== $bHas) {
            return $bHas <=> $aHas;
        }
        return strcasecmp($a['name'], $b['name']);
    });
    return $list;
}

function bbms_add_manual_party_khata_entry(string $partyName, string $phone, string $entryType, float $amount, string $description, int $uid, ?string $entryDate = null): array
{
    $partyName = trim(preg_replace('/\s+/', ' ', $partyName));
    $phone = trim($phone);
    $description = trim($description);
    $parsedEntryDate = ($entryDate !== null && trim($entryDate) !== '')
        ? (bbms_parse_date($entryDate, date('Y-m-d')) ?: date('Y-m-d'))
        : date('Y-m-d');
    if ($partyName === '') {
        throw new RuntimeException('Please enter Party Name.');
    }

    db_begin();
    try {
        $hosp = bbms_create_or_update_quick_hospital($partyName, $phone, $uid);
        $hospId = (int)$hosp['id'];

        if ($entryType === 'note') {
            if ($description === '') {
                throw new RuntimeException('Please write a Note / Message first.');
            }
            $patId = bbms_get_or_create_hospital_account_patient($hospId, 'O+', $uid);
            $invNo = next_document_number('invoice');
            $invId = db_insert(
                "INSERT INTO invoices (invoice_number, invoice_date, hospital_id, patient_id, subtotal, discount_amount, tax_amount, total_amount, paid_amount, balance_amount, status, notes, created_by)
                 VALUES (?, ?, ?, ?, 0.00, 0, 0, 0.00, 0.00, 0.00, 'Paid', ?, ?)",
                [$invNo, $parsedEntryDate, $hospId, $patId, '[Khata Note] ' . $description, $uid]
            );
            db_insert(
                "INSERT INTO invoice_items (invoice_id, item_type, description, quantity, unit_price, line_total)
                 VALUES (?, 'Khata Note', ?, 1, 0.00, 0.00)",
                [$invId, $description]
            );
            audit_log('MANUAL_KHATA_NOTE', 'finance', $invId, $invNo, null, ['party' => $partyName, 'note' => $description, 'date' => $parsedEntryDate]);
        } elseif ($amount > 0) {
            if ($entryType === 'receivable') {
                $patId = bbms_get_or_create_hospital_account_patient($hospId, 'O+', $uid);
                $invNo = next_document_number('invoice');
                $desc = $description !== '' ? $description : 'Manual Khata Receivable (لینے ہیں)';
                $invId = db_insert(
                    "INSERT INTO invoices (invoice_number, invoice_date, hospital_id, patient_id, subtotal, discount_amount, tax_amount, total_amount, paid_amount, balance_amount, status, notes, created_by)
                     VALUES (?, ?, ?, ?, ?, 0, 0, ?, 0.00, ?, 'Unpaid', ?, ?)",
                    [$invNo, $parsedEntryDate, $hospId, $patId, $amount, $amount, $amount, '[Manual Khata Receivable] ' . $desc, $uid]
                );
                db_insert(
                    "INSERT INTO invoice_items (invoice_id, item_type, description, quantity, unit_price, line_total)
                     VALUES (?, 'Khata Entry', ?, 1, ?, ?)",
                    [$invId, $desc, $amount, $amount]
                );
                audit_log('MANUAL_KHATA_RECEIVABLE', 'finance', $invId, $invNo, null, ['party' => $partyName, 'amount' => $amount, 'date' => $parsedEntryDate]);
            } elseif ($entryType === 'payable') {
                $expCode = next_document_number('expense');
                $desc = $description !== '' ? $description : 'Manual Khata Payable (دینے ہیں)';
                $expId = db_insert(
                    "INSERT INTO expenses (expense_code, expense_date, category, amount, payment_method, vendor_name, description, created_by, approved_by, approved_at, status)
                     VALUES (?, ?, 'Party Khata Payable', ?, 'Due', ?, ?, ?, ?, NOW(), 'Approved')",
                    [$expCode, $parsedEntryDate, $amount, $partyName, $desc, $uid, $uid]
                );
                audit_log('MANUAL_KHATA_PAYABLE', 'finance', $expId, $expCode, null, ['party' => $partyName, 'amount' => $amount, 'date' => $parsedEntryDate]);
            }
        }

        db_commit();
        return ['name' => (string)$hosp['hospital_name'], 'hospital_id' => $hospId, 'entry_type' => $entryType, 'amount' => $amount];
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}

function bbms_update_receivable_invoice(int $invId, float $newAmount, string $newDate, string $newDesc, int $uid): array
{
    if ($invId <= 0) {
        throw new RuntimeException('Invalid receivable entry.');
    }
    $newAmount = max(0.0, round($newAmount, 2));
    $parsedDate = trim($newDate) !== '' ? (bbms_parse_date($newDate, date('Y-m-d')) ?: date('Y-m-d')) : date('Y-m-d');
    $newDesc = trim($newDesc);

    db_begin();
    try {
        $inv = db_fetch_one("SELECT * FROM invoices WHERE id = ? AND is_deleted = 0 FOR UPDATE", [$invId], 'i');
        if (!$inv) {
            throw new RuntimeException('Receivable entry not found.');
        }
        $paid = round((float)$inv['paid_amount'], 2);
        if ($newAmount + 0.009 < $paid) {
            throw new RuntimeException('Amount cannot be less than already received (' . format_money($paid) . '). Reverse the receipt first.');
        }
        $oldNotes = (string)($inv['notes'] ?? '');
        $isNote = (strpos($oldNotes, '[Khata Note]') === 0);
        if (!$isNote && $newAmount <= 0.009 && $paid <= 0.009 && $newDesc === '') {
            throw new RuntimeException('Please enter a valid Amount or Note.');
        }
        $newBal = max(0.0, round($newAmount - $paid, 2));
        if ($newAmount <= 0.009 && $paid <= 0.009) {
            $newStat = 'Paid';
            $finalNotes = $newDesc !== '' ? '[Khata Note] ' . $newDesc : '[Khata Note] Reminder';
        } else {
            $newStat = $newBal <= 0.009 ? 'Paid' : ($paid > 0.009 ? 'Partially Paid' : 'Unpaid');
            $finalNotes = $newDesc !== '' ? $newDesc : $oldNotes;
        }
        db_exec(
            "UPDATE invoices SET invoice_date = ?, subtotal = ?, total_amount = ?, balance_amount = ?, status = ?, notes = ? WHERE id = ?",
            [$parsedDate, $newAmount, $newAmount, $newBal, $newStat, $finalNotes, $invId],
            'sdddssi'
        );
        if (empty($inv['issue_id']) && $newDesc !== '') {
            $itemCnt = (int)db_fetch_val("SELECT COUNT(*) FROM invoice_items WHERE invoice_id = ?", [$invId], 'i');
            if ($itemCnt === 1) {
                db_exec(
                    "UPDATE invoice_items SET description = ?, unit_price = ?, line_total = ? WHERE invoice_id = ?",
                    [$newDesc, $newAmount, $newAmount, $invId],
                    'sddi'
                );
            }
        }
        audit_log('RECEIVABLE_ENTRY_UPDATED', 'finance', $invId, (string)$inv['invoice_number'], ['amount' => $inv['total_amount'], 'date' => $inv['invoice_date']], ['amount' => $newAmount, 'date' => $parsedDate, 'notes' => $finalNotes]);
        db_commit();
        return ['invoice_number' => (string)$inv['invoice_number'], 'total_amount' => $newAmount];
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}

function bbms_delete_receivable_invoice(int $invId, int $uid): array
{
    if ($invId <= 0) {
        throw new RuntimeException('Invalid receivable entry.');
    }
    db_begin();
    try {
        $inv = db_fetch_one("SELECT * FROM invoices WHERE id = ? AND is_deleted = 0 FOR UPDATE", [$invId], 'i');
        if (!$inv) {
            throw new RuntimeException('Receivable entry not found.');
        }
        if ((int)($inv['issue_id'] ?? 0) > 0) {
            throw new RuntimeException('Blood issue bills cannot be deleted from here. Use Return if needed.');
        }
        if ((float)$inv['paid_amount'] > 0.009) {
            throw new RuntimeException('Cannot delete an entry that already has payments received. Reverse the receipt first.');
        }
        db_exec("UPDATE invoices SET is_deleted = 1, status = 'Cancelled' WHERE id = ?", [$invId], 'i');
        audit_log('RECEIVABLE_ENTRY_DELETED', 'finance', $invId, (string)$inv['invoice_number'], ['amount' => $inv['total_amount'], 'notes' => $inv['notes']], ['is_deleted' => 1]);
        db_commit();
        return ['invoice_number' => (string)$inv['invoice_number']];
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}

function bbms_delete_supplier_expense(int $expId, int $uid): array
{
    if ($expId <= 0) {
        throw new RuntimeException('Invalid payable entry.');
    }
    db_begin();
    try {
        $exp = db_fetch_one("SELECT * FROM expenses WHERE id = ? AND is_deleted = 0 FOR UPDATE", [$expId], 'i');
        if (!$exp) {
            throw new RuntimeException('Payable entry not found.');
        }
        $removedBags = 0;
        if (in_array((string)($exp['category'] ?? ''), ['Blood Bags Purchase', 'Blood Stock Purchase'], true)) {
            $linkedUnits = bbms_find_units_for_purchase_expense($exp);
            $unitIdsToDel = [];
            foreach ($linkedUnits as $lu) {
                if (!in_array((string)($lu['inventory_status'] ?? ''), ['Available', 'Pending Verification'], true)) {
                    throw new RuntimeException("Cannot delete: linked bag {$lu['barcode']} is already '{$lu['inventory_status']}'.");
                }
                $unitIdsToDel[] = (int)$lu['id'];
            }
            if (!empty($unitIdsToDel)) {
                $ph = implode(',', array_fill(0, count($unitIdsToDel), '?'));
                db_exec(
                    "UPDATE blood_units SET is_deleted = 1, inventory_status = 'Discarded', notes = CONCAT(COALESCE(notes,''), ?) WHERE id IN ({$ph})",
                    array_merge([' [Deleted via Party Khata]'], $unitIdsToDel)
                );
                $removedBags = count($unitIdsToDel);
            }
        }
        db_exec(
            "UPDATE expenses SET status = 'Voided', is_deleted = 1, deleted_at = NOW(), deleted_by = ? WHERE id = ?",
            [$uid, $expId],
            'ii'
        );
        audit_log('SUPPLIER_EXPENSE_DELETED', 'finance', $expId, (string)$exp['expense_code'], ['amount' => $exp['amount'], 'vendor' => $exp['vendor_name'], 'removed_bags' => $removedBags], ['is_deleted' => 1]);
        db_commit();
        return ['expense_code' => (string)$exp['expense_code'], 'removed_bags' => $removedBags];
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}


/**
 * Add or update a registered patient in Patient Khata with optional opening receivable balance.
 */
function bbms_add_manual_patient_khata_entry(
    string $patientName,
    string $phone,
    string $bloodGroup,
    int $hospitalId,
    float $amount,
    string $description,
    int $uid
): array {
    $patientName = trim(preg_replace('/\s+/', ' ', $patientName));
    $phone = trim($phone);
    $description = trim($description);
    if ($patientName === '') {
        throw new RuntimeException('Please enter Patient Name.');
    }
    $validBgs = get_blood_groups();
    if (!in_array($bloodGroup, $validBgs, true)) {
        $bloodGroup = 'O+';
    }
    if ($hospitalId <= 0) {
        $walkIn = db_fetch_one("SELECT id FROM hospitals WHERE is_deleted = 0 AND hospital_name = 'Walk-In / Direct Counter' ORDER BY id ASC LIMIT 1");
        $hospitalId = (int)($walkIn['id'] ?? 1);
    }

    db_begin();
    try {
        $existing = bbms_find_matching_party_patient($patientName, $phone, $hospitalId, true);
        if ($existing) {
            $patId = (int)$existing['id'];
            $patCode = (string)$existing['patient_code'];
            $patName = (string)$existing['full_name'];
            $patPhone = trim((string)($existing['contact_phone'] ?? ''));
            $patHospId = (int)($existing['hospital_id'] ?? $hospitalId);
            if ($patPhone === '' && $phone !== '') {
                db_exec("UPDATE patients SET contact_phone = ? WHERE id = ?", [$phone, $patId], 'si');
                $patPhone = $phone;
            }
        } else {
            $patCode = next_document_number('patient');
            $patId = db_insert(
                "INSERT INTO patients (patient_code, full_name, gender, age_years, hospital_id, blood_group, contact_phone, status, created_by)
                 VALUES (?, ?, 'Male', 0, ?, ?, ?, 'Active', ?)",
                [$patCode, $patientName, $hospitalId, $bloodGroup, $phone, $uid]
            );
            $patName = $patientName;
            $patPhone = $phone;
            $patHospId = $hospitalId;
            audit_log('PATIENT_CREATED', 'patients', $patId, $patCode, null, ['name' => $patName, 'source' => 'Patient Khata']);
        }

        if ($amount > 0) {
            $invNo = next_document_number('invoice');
            $desc = $description !== '' ? $description : 'Manual Patient Khata Receivable (مریض کھاتہ)';
            $invId = db_insert(
                "INSERT INTO invoices (invoice_number, invoice_date, hospital_id, patient_id, subtotal, discount_amount, tax_amount, total_amount, paid_amount, balance_amount, status, notes, created_by)
                 VALUES (?, CURDATE(), ?, ?, ?, 0, 0, ?, 0.00, ?, 'Unpaid', ?, ?)",
                [$invNo, $patHospId ?: $hospitalId, $patId, $amount, $amount, $amount, '[Manual Patient Khata] ' . $desc, $uid]
            );
            db_insert(
                "INSERT INTO invoice_items (invoice_id, item_type, description, quantity, unit_price, line_total)
                 VALUES (?, 'Khata Entry', ?, 1, ?, ?)",
                [$invId, $desc, $amount, $amount]
            );
            audit_log('MANUAL_PATIENT_KHATA', 'finance', $invId, $invNo, null, ['patient_id' => $patId, 'amount' => $amount]);
        }

        db_commit();
        return [
            'patient_id' => $patId,
            'patient_code' => $patCode,
            'name' => $patName,
            'key' => bbms_party_key_from_row($patName, $patPhone, $patHospId),
        ];
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}


/**
 * Cancel / Return an issued blood transaction (Patient Issue, Bulk Sale, or Separation Only):
 * - Restores issued blood unit(s) back to Available stock (or Expired if past expiry date)
 * - Voids linked invoices, due balances, and payments so stock, sales & Khata due stay accurate
 */
function bbms_cancel_or_return_issue(int $issueId, string $reason, int $uid): array
{
    if ($issueId <= 0) {
        throw new RuntimeException('Invalid Blood Issue ID.');
    }
    $cleanReason = trim($reason) !== '' ? trim($reason) : 'Bag returned / entry cancelled by staff';

    db_begin();
    try {
        $issue = db_fetch_one("SELECT * FROM blood_issues WHERE id = ? FOR UPDATE", [$issueId], 'i');
        if (!$issue || $issue['status'] === 'Voided') {
            throw new RuntimeException('This Blood Issue / Sale entry was not found or is already cancelled.');
        }

        $sepLog = db_fetch_one("SELECT * FROM separation_only_logs WHERE issue_id = ? FOR UPDATE", [$issueId], 'i');
        $items = db_fetch_all("SELECT * FROM blood_issue_items WHERE issue_id = ? ORDER BY id ASC", [$issueId], 'i');
        $invoices = db_fetch_all("SELECT * FROM invoices WHERE issue_id = ? AND is_deleted = 0 FOR UPDATE", [$issueId], 'i');

        $restoredCount = 0;
        $today = date('Y-m-d');

        if ($sepLog) {
            $sepCode = (string)$sepLog['sep_code'];
            $sepPattern = 'Separation Only (' . $sepCode . ')%';
            $issuedUnitIds = array_map(static fn($it) => (int)$it['blood_unit_id'], $items);
            $sepUnits = db_fetch_all(
                "SELECT id, inventory_status FROM blood_units WHERE notes LIKE ? AND is_deleted = 0 FOR UPDATE",
                [$sepPattern],
                's'
            );
            foreach ($sepUnits as $su) {
                $suId = (int)$su['id'];
                if (!in_array($suId, $issuedUnitIds, true) && $su['inventory_status'] === 'Issued') {
                    throw new RuntimeException("Cannot cancel {$sepCode}: a reserved component bag from this separation has already been issued separately.");
                }
            }
            if (!empty($sepUnits)) {
                db_exec(
                    "UPDATE blood_units
                     SET is_deleted = 1, inventory_status = 'Transferred', deleted_at = NOW(), deleted_by = ?,
                         notes = TRIM(CONCAT(COALESCE(notes, ''), ' [Cancelled: ', ?, ']'))
                     WHERE notes LIKE ? AND is_deleted = 0",
                    [$uid, $cleanReason, $sepPattern],
                    'iss'
                );
            }
            db_exec("DELETE FROM separation_only_logs WHERE id = ?", [(int)$sepLog['id']], 'i');
        } else {
            foreach ($items as $it) {
                $unitId = (int)$it['blood_unit_id'];
                $unit = db_fetch_one("SELECT * FROM blood_units WHERE id = ? AND is_deleted = 0 FOR UPDATE", [$unitId], 'i');
                if (!$unit || $unit['inventory_status'] !== 'Issued') {
                    continue;
                }
                $targetStatus = ($unit['expiry_date'] < $today) ? 'Expired' : 'Available';
                db_exec(
                    "UPDATE blood_units
                     SET inventory_status = ?, is_reserved = 0, reserved_for_request_id = NULL,
                         is_quarantined = 0, quarantine_reason = NULL
                     WHERE id = ?",
                    [$targetStatus, $unitId],
                    'si'
                );
                record_inventory_movement([
                    'blood_unit_id' => $unitId,
                    'from_status' => 'Issued',
                    'to_status' => $targetStatus,
                    'from_location_id' => null,
                    'to_location_id' => $unit['storage_location_id'] ? (int)$unit['storage_location_id'] : null,
                    'transaction_type' => 'Return',
                    'reference_type' => 'blood_issue_cancel',
                    'reference_id' => $issueId,
                    'reference_code' => (string)$issue['issue_code'],
                    'reason' => $cleanReason,
                ]);
                if ($targetStatus === 'Available') {
                    $restoredCount++;
                }
            }
        }

        $reqId = (int)($issue['request_id'] ?? 0);
        if ($reqId > 0) {
            db_exec("UPDATE crossmatch_records SET is_valid = 0 WHERE request_id = ?", [$reqId], 'i');
            db_exec("UPDATE blood_requests SET status = 'Cancelled', units_fulfilled = 0 WHERE id = ?", [$reqId], 'i');
        }

        $voidedDue = 0.0;
        $voidedPaid = 0.0;
        foreach ($invoices as $inv) {
            $invId = (int)$inv['id'];
            $voidedDue += (float)$inv['balance_amount'];
            $voidedPaid += (float)$inv['paid_amount'];

            db_exec(
                "UPDATE payments
                 SET status = 'Voided',
                     notes = TRIM(CONCAT(COALESCE(notes, ''), ' [Voided: Return/Cancel ', ?, ']'))
                 WHERE invoice_id = ? AND status != 'Voided'",
                [(string)$issue['voucher_number'], $invId],
                'si'
            );
            db_exec(
                "UPDATE invoices
                 SET status = 'Voided', paid_amount = 0.00, balance_amount = 0.00,
                     notes = TRIM(CONCAT(COALESCE(notes, ''), ' [Voided: ', ?, ']'))
                 WHERE id = ?",
                [$cleanReason, $invId],
                'si'
            );
        }

        $shareExpId = (int)($issue['share_expense_id'] ?? 0);
        if ($shareExpId > 0) {
            db_exec(
                "UPDATE expenses SET status = 'Voided', is_deleted = 1, deleted_at = NOW(), deleted_by = ? WHERE id = ? AND is_deleted = 0",
                [$uid, $shareExpId],
                'ii'
            );
        }

        db_exec(
            "UPDATE blood_issues
             SET status = 'Voided',
                 notes = TRIM(CONCAT(COALESCE(notes, ''), ' [Cancelled/Returned: ', ?, ']'))
             WHERE id = ?",
            [$cleanReason, $issueId],
            'si'
        );

        audit_log(
            'ISSUE_CANCELLED_RETURNED',
            'blood_issues',
            $issueId,
            (string)$issue['issue_code'],
            null,
            [
                'voucher' => $issue['voucher_number'],
                'is_separation' => (bool)$sepLog,
                'restored_bags' => $restoredCount,
                'voided_due' => round($voidedDue, 2),
                'voided_paid' => round($voidedPaid, 2),
                'reason' => $cleanReason,
            ]
        );

        db_commit();
        return [
            'issue_id' => $issueId,
            'issue_code' => (string)$issue['issue_code'],
            'voucher_number' => (string)$issue['voucher_number'],
            'is_separation' => (bool)$sepLog,
            'sep_code' => $sepLog ? (string)$sepLog['sep_code'] : '',
            'restored_bags' => $restoredCount,
            'voided_due' => round($voidedDue, 2),
            'voided_paid' => round($voidedPaid, 2),
        ];
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}


/**
 * Format standard flash success message after bbms_cancel_or_return_issue().
 */
function bbms_format_return_issue_flash(array $res): string
{
    $dueTxt = $res['voided_due'] > 0 ? ' & cleared Due ' . format_money($res['voided_due']) : '';
    $paidTxt = $res['voided_paid'] > 0 ? ' (voided Paid ' . format_money($res['voided_paid']) . ')' : '';
    if (!empty($res['is_separation'])) {
        return "Cancelled Separation Only entry ({$res['sep_code']}) & voided bill{$dueTxt}{$paidTxt}.";
    }
    return "Returned {$res['restored_bags']} bag(s) back to Available Stock & cancelled {$res['voucher_number']}{$dueTxt}{$paidTxt}.";
}

/**
 * Render a compact, CSRF-protected Return / Cancel Issue form button.
 */
function bbms_render_return_issue_form(
    int $issueId,
    string $partyLabel,
    string $hiddenFieldsHtml = '',
    string $btnClass = 'btn btn-sm btn-outline-danger py-0 px-2',
    string $btnLabel = 'Return / Cancel',
    string $title = 'Return bag(s) back to Available Stock & cancel bill/due'
): string {
    $confirmMsg = 'Return bag(s) to stock and cancel bill/due for ' . $partyLabel . '?';
    return '<form method="post" class="d-inline" onsubmit="return confirm(' . htmlspecialchars(json_encode($confirmMsg), ENT_QUOTES, 'UTF-8') . ');">'
        . csrf_field()
        . '<input type="hidden" name="action" value="cancel_return_issue">'
        . '<input type="hidden" name="issue_id" value="' . $issueId . '">'
        . $hiddenFieldsHtml
        . '<button type="submit" class="' . e($btnClass) . '" title="' . e($title) . '">'
        . '<i class="bi bi-arrow-counterclockwise"></i>' . ($btnLabel !== '' ? ' ' . e($btnLabel) : '')
        . '</button></form>';
}

/**
 * Resolve Hospital ID for Direct Donor Bleed (custom hospital -> selected hospital -> Pvt Hospital).
 */
function bbms_resolve_direct_donor_hospital(array $post): int
{
    $hospitalSel = trim((string)($post['hospital_id'] ?? '0'));
    $customHospitalName = trim((string)($post['custom_hospital_name'] ?? ''));
    if ($customHospitalName !== '') {
        return bbms_get_or_create_custom_hospital($customHospitalName);
    }
    if ((int)$hospitalSel > 0) {
        return (int)$hospitalSel;
    }
    return bbms_get_or_create_custom_hospital('Pvt Hospital');
}

/**
 * Create or link a Patient record in Patient Khata from Direct Donor Bleed form data.
 */
function bbms_save_or_link_direct_patient(
    array $post,
    int $hospitalId,
    int $uid,
    array $bloodGroups,
    string $receiverPhone = ''
): array {
    $patientName = trim((string)($post['new_patient_name'] ?? ''));
    if ($patientName === '') {
        throw new RuntimeException('Please enter Patient Full Name.');
    }
    $patientPhone = trim((string)($post['new_patient_phone'] ?? $receiverPhone));
    $patientGender = in_array($post['new_patient_gender'] ?? '', ['Male', 'Female', 'Other'], true)
        ? $post['new_patient_gender']
        : 'Male';
    $patientAgeRaw = trim((string)($post['new_patient_age'] ?? ''));
    $patientAge = ($patientAgeRaw !== '' && is_numeric($patientAgeRaw)) ? max(0, min(120, (int)$patientAgeRaw)) : null;
    $patientBg = trim((string)($post['new_patient_blood_group'] ?? ''));
    if (!in_array($patientBg, $bloodGroups, true)) {
        throw new RuntimeException('Please select Patient Blood Group.');
    }
    $doctorName = trim((string)($post['doctor_name'] ?? '')) ?: 'Attending Physician';
    $diagnosis = trim((string)($post['new_diagnosis'] ?? 'Direct Donor Transfusion')) ?: 'Direct Donor Transfusion';
    $linkKhata = !empty($post['link_existing_khata']);

    $matchedPat = $linkKhata
        ? bbms_find_matching_party_patient($patientName, $patientPhone, $hospitalId, true)
        : null;
    $wasLinked = false;
    if ($matchedPat) {
        $patientId = (int)$matchedPat['id'];
        $wasLinked = true;
        if ($patientPhone !== '' && empty($matchedPat['contact_phone'])) {
            db_exec("UPDATE patients SET contact_phone = ? WHERE id = ?", [$patientPhone, $patientId], 'si');
        }
        if ($patientAge !== null && empty($matchedPat['age_years'])) {
            db_exec("UPDATE patients SET age_years = ? WHERE id = ?", [$patientAge, $patientId], 'ii');
        }
    } else {
        $patCode = next_document_number('patient');
        $patientId = db_insert(
            "INSERT INTO patients (patient_code, full_name, gender, age_years, hospital_id, consultant_name, blood_group, diagnosis, contact_phone, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?)",
            [$patCode, $patientName, $patientGender, $patientAge, $hospitalId, $doctorName, $patientBg, $diagnosis, $patientPhone, $uid]
        );
        audit_log('PATIENT_CREATED', 'patients', $patientId, $patCode, null, [
            'name' => $patientName,
            'blood_group' => $patientBg,
            'gender' => $patientGender,
            'age' => $patientAge,
            'phone' => $patientPhone,
        ]);
    }

    $row = db_fetch_one(
        "SELECT p.*, COALESCE(h.hospital_name, 'Pvt Hospital') AS hospital_name,
                COALESCE((SELECT SUM(inv.balance_amount) FROM invoices inv WHERE inv.patient_id = p.id AND inv.is_deleted = 0 AND inv.status IN ('Unpaid','Partially Paid')), 0) AS due_balance
         FROM patients p
         LEFT JOIN hospitals h ON h.id = p.hospital_id
         WHERE p.id = ? LIMIT 1",
        [$patientId],
        'i'
    );
    return [
        'id' => $patientId,
        'patient_code' => (string)($row['patient_code'] ?? ''),
        'full_name' => (string)($row['full_name'] ?? $patientName),
        'age_years' => ($row['age_years'] ?? null) !== null ? (int)$row['age_years'] : null,
        'gender' => (string)($row['gender'] ?? $patientGender),
        'blood_group' => (string)($row['blood_group'] ?? $patientBg),
        'blood_group_label' => format_blood_group((string)($row['blood_group'] ?? $patientBg)),
        'hospital_id' => (int)($row['hospital_id'] ?? $hospitalId),
        'hospital_name' => (string)($row['hospital_name'] ?? 'Pvt Hospital'),
        'consultant_name' => (string)($row['consultant_name'] ?? ''),
        'diagnosis' => (string)($row['diagnosis'] ?? ''),
        'contact_phone' => (string)($row['contact_phone'] ?? ''),
        'due_balance' => (float)($row['due_balance'] ?? 0),
        'linked' => $wasLinked,
    ];
}

/**
 * Direct / Replacement Donor Bleed -> Optional Separation -> Immediate Patient Issue (+ Keep Remaining Stock + Deduct Consumables).
 * Works completely outside shelf inventory unless remaining separated parts are ticked to add into Available Stock.
 */
function bbms_execute_direct_donor_issue(array $post, int $uid, array $bloodGroups): array
{
    bbms_simple_defaults_ensure();
    bbms_consumables_ensure();
    bbms_ensure_issue_donor_overrides_table();
    bbms_ensure_issue_share_columns();
    bbms_ensure_receiver_relation_column();

    $patientMode = (($post['patient_mode'] ?? 'new') === 'existing') ? 'existing' : 'new';
    $existingPartyRaw = trim((string)($post['existing_patient_id'] ?? ''));
    $hospitalSel = trim((string)($post['hospital_id'] ?? '0'));
    $customHospitalName = trim((string)($post['custom_hospital_name'] ?? ''));
    $doctorName = trim((string)($post['doctor_name'] ?? '')) ?: 'Attending Physician';
    $notes = trim((string)($post['notes'] ?? ''));

    // Parse 1 or more Donor & Bleed entries (`donors[]` array or legacy flat POST fields)
    $rawDonors = [];
    if (!empty($post['donors']) && is_array($post['donors'])) {
        foreach ($post['donors'] as $dRow) {
            if (!is_array($dRow)) {
                continue;
            }
            $dn = trim((string)($dRow['donor_name'] ?? ''));
            $dbag = trim((string)($dRow['bag_number'] ?? ''));
            if ($dn === '' && $dbag === '' && count($post['donors']) > 1) {
                continue;
            }
            $rawDonors[] = $dRow;
        }
    }
    if (empty($rawDonors)) {
        $rawDonors[] = $post;
    }

    $donorSpecs = [];
    $allWbIssued = true;
    $issuedCompSet = [];
    foreach ($rawDonors as $idx => $dRow) {
        $num = $idx + 1;
        $dName = trim((string)($dRow['donor_name'] ?? ''));
        $dAge = max(16, min(80, (int)($dRow['donor_age'] ?? 28)));
        $dSex = in_array($dRow['donor_sex'] ?? '', ['Male', 'Female', 'Other'], true) ? $dRow['donor_sex'] : 'Male';
        $dBg = trim((string)($dRow['donor_bg'] ?? ''));
        $dPhone = trim((string)($dRow['donor_phone'] ?? '0000-0000000')) ?: '0000-0000000';
        $dBag = trim((string)($dRow['bag_number'] ?? ''));
        $dBagsQty = max(1, min(10, (int)($dRow['bags_qty'] ?? 1)));
        $dVolRaw = trim((string)($dRow['volume_ml'] ?? ''));
        $dVol = ($dVolRaw !== '' && is_numeric($dVolRaw) && (int)$dVolRaw > 0) ? (int)$dVolRaw : null;
        $dScr = (($dRow['screening_method'] ?? 'simple') === 'elisa') ? 'elisa' : 'simple';
        $dTimeRaw = trim((string)($dRow['issue_time'] ?? date('H:i')));
        $dTime = preg_match('/^\d{2}:\d{2}$/', $dTimeRaw) ? ($dTimeRaw . ':00') : date('H:i:s');
        $dDt = date('Y-m-d') . ' ' . $dTime;

        if ($dName === '') {
            throw new RuntimeException("Please enter Donor Name for Donor #{$num}.");
        }
        if (!in_array($dBg, $bloodGroups, true)) {
            throw new RuntimeException("Please select Donor Blood Group for Donor #{$num}.");
        }

        $dCompSel = strtoupper(trim((string)($dRow['issued_component'] ?? '')));
        if (str_contains($dCompSel, '+')) {
            $comboParts = array_values(array_filter(array_map('trim', explode('+', $dCompSel)), static fn(string $c): bool => in_array($c, ['WB', 'PCV', 'FFP', 'PLT'], true)));
            if (empty($comboParts)) {
                $comboParts = ['PLT'];
            }
            $comboBags = is_array($dRow['combo_bag_numbers'] ?? null) ? $dRow['combo_bag_numbers'] : [];
            foreach ($comboParts as $cPart) {
                $partBag = trim((string)($comboBags[$cPart] ?? '')) ?: $dBag;
                if ($partBag === '') {
                    throw new RuntimeException("Please enter Blood Bag Number for {$cPart} (Donor #{$num}).");
                }
                if ($cPart !== 'WB') {
                    $allWbIssued = false;
                }
                $issuedCompSet[$cPart] = true;
                $donorSpecs[] = [
                    'donor_name' => $dName,
                    'donor_age' => $dAge,
                    'donor_sex' => $dSex,
                    'donor_bg' => $dBg,
                    'donor_phone' => $dPhone,
                    'bag_number' => $partBag,
                    'bags_qty' => $dBagsQty,
                    'volume_ml' => $dVol,
                    'screening_method' => $dScr,
                    'issue_time' => $dTime,
                    'issue_dt' => $dDt,
                    'issued_component' => $cPart,
                ];
            }
            continue;
        }

        if ($dBag === '') {
            throw new RuntimeException("Please enter Blood Bag Number for Donor #{$num}.");
        }

        if (!in_array($dCompSel, ['WB', 'PCV', 'FFP', 'PLT'], true)) {
            $dCompSel = !empty($post['do_separation'])
                ? (strtoupper(trim((string)($post['issue_components'][0] ?? 'PLT'))) ?: 'PLT')
                : 'WB';
        }
        if ($dCompSel !== 'WB') {
            $allWbIssued = false;
        }
        $issuedCompSet[$dCompSel] = true;

        $donorSpecs[] = [
            'donor_name' => $dName,
            'donor_age' => $dAge,
            'donor_sex' => $dSex,
            'donor_bg' => $dBg,
            'donor_phone' => $dPhone,
            'bag_number' => $dBag,
            'bags_qty' => $dBagsQty,
            'volume_ml' => $dVol,
            'screening_method' => $dScr,
            'issue_time' => $dTime,
            'issue_dt' => $dDt,
            'issued_component' => $dCompSel,
        ];
    }

    $primarySpec = $donorSpecs[0];
    $donorName = $primarySpec['donor_name'];
    $donorBg = $primarySpec['donor_bg'];
    $bagInput = $primarySpec['bag_number'];
    $issueTime = $primarySpec['issue_time'];
    $issueDt = $primarySpec['issue_dt'];

    $keptAliases = $allWbIssued
        ? []
        : array_values(array_intersect(['PCV', 'FFP', 'PLT'], array_map('strtoupper', (array)($post['keep_components'] ?? []))));
    $keepQtyMap = [];
    foreach ($keptAliases as $ka) {
        $keepQtyMap[$ka] = max(1, min(20, (int)($post['keep_qty'][$ka] ?? 1)));
    }
    $issuedAliases = array_keys($issuedCompSet);

    $keepBagNumbers = [];
    if (is_array($post['keep_bag_numbers'] ?? null)) {
        foreach ($post['keep_bag_numbers'] as $kKey => $kVal) {
            $kNorm = strtoupper(trim((string)$kKey));
            $vTrim = trim((string)$kVal);
            if (in_array($kNorm, ['PCV', 'FFP', 'PLT'], true) && $vTrim !== '') {
                $keepBagNumbers[$kNorm] = $vTrim;
            }
        }
    }

    $crossmatchMode = (($post['crossmatch_mode'] ?? 'compatible') === 'without') ? 'without' : 'compatible';
    $discount = max(0.0, (float)($post['discount_amount'] ?? 0));
    $paidAmount = max(0.0, (float)($post['paid_amount'] ?? 0));
    $paymentMethod = trim((string)($post['payment_method'] ?? 'Cash'));
    $receiverPhone = trim((string)($post['receiver_phone'] ?? ''));
    $receiverRelation = trim((string)($post['receiver_relation'] ?? ''));

    // Component DB rows lookup
    $compDbCodes = ['WB' => 'WB', 'PCV' => 'PRBC', 'FFP' => 'FFP', 'PLT' => 'PLT'];
    $compRows = [];
    foreach (db_fetch_all("SELECT * FROM blood_components WHERE is_deleted = 0 AND code IN ('WB','PRBC','FFP','PLT')") as $cr) {
        $compRows[$cr['code']] = $cr;
    }
    foreach ($issuedAliases as $al) {
        if (empty($compRows[$compDbCodes[$al]])) {
            throw new RuntimeException("Component '{$compDbCodes[$al]}' is not configured.");
        }
    }
    foreach ($keptAliases as $al) {
        if (empty($compRows[$compDbCodes[$al]])) {
            throw new RuntimeException("Component '{$compDbCodes[$al]}' is not configured.");
        }
    }

    $locMap = [];
    foreach (db_fetch_all("SELECT id, location_code FROM storage_locations WHERE is_deleted = 0") as $sl) {
        $locMap[$sl['location_code']] = (int)$sl['id'];
    }
    $mainLocId = bbms_get_main_available_location_id();

    db_begin();
    try {
        $hospitalId = bbms_resolve_direct_donor_hospital($post);
        $billPartyRawPre = trim((string)($post['bill_party_hospital_id'] ?? '0'));
        $customBillPartyPre = trim((string)($post['custom_bill_party_name'] ?? ''));
        $willUseBillParty = ($billPartyRawPre === '__custom__' && $customBillPartyPre !== '') || ($billPartyRawPre !== '' && $billPartyRawPre !== '0' && ctype_digit($billPartyRawPre) && (int)$billPartyRawPre > 0);
        $reportAgeSex = '';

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
                $patientId = bbms_get_or_create_hospital_account_patient($selHospId, $donorBg, $uid);
                $patientName = (string)$selHosp['hospital_name'];
                $patientBg = $donorBg;
                $doctorName = 'Hospital Order';
            } else {
                $existingPatientId = str_starts_with($existingPartyRaw, 'P:')
                    ? (int)substr($existingPartyRaw, 2)
                    : (int)$existingPartyRaw;
                $pat = db_fetch_one("SELECT * FROM patients WHERE id = ? AND is_deleted = 0", [$existingPatientId], 'i');
                if (!$pat) {
                    throw new RuntimeException('Please select a valid Existing Patient / Party.');
                }
                $patientId = (int)$pat['id'];
                $patientName = (string)$pat['full_name'];
                $patientBg = (string)$pat['blood_group'];
                $reportAgeSex = (!empty($pat['age_years']) && (int)$pat['age_years'] > 0)
                    ? ((int)$pat['age_years'] . ' Y / ' . ($pat['gender'] ?: 'Male'))
                    : (string)($pat['gender'] ?: 'Male');
            }
        } elseif ($willUseBillParty) {
            $patientName = trim((string)($post['new_patient_name'] ?? ''));
            if ($patientName === '') {
                throw new RuntimeException('Please enter Patient Full Name.');
            }
            $patientBg = trim((string)($post['new_patient_blood_group'] ?? ''));
            if (!in_array($patientBg, $bloodGroups, true)) {
                throw new RuntimeException('Please select Patient Blood Group.');
            }
            $pGenderTmp = in_array($post['new_patient_gender'] ?? '', ['Male', 'Female', 'Other'], true)
                ? $post['new_patient_gender']
                : 'Male';
            $pAgeRaw = trim((string)($post['new_patient_age'] ?? ''));
            $reportAgeSex = ($pAgeRaw !== '' && is_numeric($pAgeRaw) && (int)$pAgeRaw > 0)
                ? ((int)$pAgeRaw . ' Y / ' . $pGenderTmp)
                : $pGenderTmp;
            $patientId = 0;
        } else {
            $savedPat = bbms_save_or_link_direct_patient($post, $hospitalId, $uid, $bloodGroups, $receiverPhone);
            $patientId = (int)$savedPat['id'];
            $patientName = (string)$savedPat['full_name'];
            $patientBg = (string)$savedPat['blood_group'];
            $reportAgeSex = (!empty($savedPat['age_years']) && (int)$savedPat['age_years'] > 0)
                ? ((int)$savedPat['age_years'] . ' Y / ' . ($savedPat['gender'] ?: 'Male'))
                : (string)($savedPat['gender'] ?: 'Male');
        }
        $receiverName = trim((string)($post['received_by'] ?? '')) ?: $patientName;

        $bpCtx = bbms_resolve_bill_party_context($post, $hospitalId, $patientName, $reportAgeSex, $patientBg, $uid);
        $isPureHospDirect = ($patientMode === 'existing' && str_starts_with($existingPartyRaw, 'H:') && empty($bpCtx['has_bill_party']));
        if (!$isPureHospDirect) {
            foreach ($donorSpecs as $dIdxCompat => $specCompat) {
                bbms_assert_blood_compatibility($patientBg, $specCompat['donor_bg'], 'Donor #' . ($dIdxCompat + 1));
            }
        }
        if (!empty($bpCtx['has_bill_party'])) {
            $hospitalId = (int)$bpCtx['bill_hospital_id'];
            $patientId = (int)$bpCtx['bill_patient_id'];
            $notes = trim($notes . ($notes !== '' ? ' | ' : '') . $bpCtx['khata_ref_note']);
        }

        $allocateBarcode = function (string $alias, int $bagIdx, string $status, string $srcBag, bool &$usedSrcFirst) use ($keepBagNumbers): string {
            if ($status === 'Available' && !empty($keepBagNumbers[$alias])) {
                $parts = array_values(array_filter(array_map('trim', explode(',', $keepBagNumbers[$alias]))));
                $customCandidate = '';
                if (isset($parts[$bagIdx - 1]) && $parts[$bagIdx - 1] !== '') {
                    $customCandidate = $parts[$bagIdx - 1];
                } elseif (!empty($parts[0])) {
                    $customCandidate = ($bagIdx === 1) ? $parts[0] : ($parts[0] . '-' . $bagIdx);
                }
                if ($customCandidate !== '') {
                    $dup = db_fetch_val("SELECT id FROM blood_units WHERE (barcode = ? OR unit_code = ?) AND is_deleted = 0 LIMIT 1", [$customCandidate, $customCandidate]);
                    if ($dup) {
                        throw new RuntimeException("Keep-in-Stock {$alias} Bag Number '{$customCandidate}' already exists in stock.");
                    }
                    return $customCandidate;
                }
            }
            if ($srcBag !== '') {
                $candidate = (!$usedSrcFirst) ? $srcBag : ($srcBag . '-' . $alias . ($bagIdx > 1 ? $bagIdx : ''));
                $dup = db_fetch_val("SELECT id FROM blood_units WHERE (barcode = ? OR unit_code = ?) AND is_deleted = 0 LIMIT 1", [$candidate, $candidate]);
                if (!$dup) {
                    $usedSrcFirst = true;
                    return $candidate;
                }
                if (!$usedSrcFirst) {
                    throw new RuntimeException("Blood Bag Number '{$srcBag}' already exists in stock.");
                }
            }
            do {
                $gen = 'NOBAG-' . date('y') . '-' . strtoupper(bin2hex(random_bytes(4)));
                $dup = db_fetch_val("SELECT id FROM blood_units WHERE barcode = ? OR unit_code = ? LIMIT 1", [$gen, $gen]);
            } while ($dup);
            return $gen;
        };

        $createUnit = function (
            string $alias,
            string $status,
            int $bagIdx,
            int $uDonId,
            int $uDonorId,
            string $uBg,
            string $uDt,
            string $uScr,
            ?int $uVol,
            string $uSrcBag,
            bool &$usedSrcFirst
        ) use ($compDbCodes, $compRows, $locMap, $mainLocId, $uid, $allocateBarcode, $notes): array {
            $dbCode = $compDbCodes[$alias];
            $comp = $compRows[$dbCode];
            $shelfDays = max(1, (int)($comp['default_shelf_life_days'] ?? 35));
            $expDate = date('Y-m-d', strtotime("+{$shelfDays} days"));

            $unitBg = ($alias === 'FFP') ? 'FFP' : $uBg;
            $abo = ($unitBg === 'FFP') ? 'FFP' : preg_replace('/[+-]/', '', $unitBg);
            $rh = ($unitBg === 'FFP') ? 'Plasma' : (str_ends_with($unitBg, '-') ? 'Negative' : 'Positive');
            $locId = ($alias === 'FFP')
                ? ($locMap['FRZ-01'] ?? $mainLocId)
                : (($alias === 'PLT') ? ($locMap['PLT-01'] ?? $mainLocId) : $mainLocId);

            $barcode = $allocateBarcode($alias, $bagIdx, $status, $uSrcBag, $usedSrcFirst);
            $volSave = $uVol ?: ($alias === 'WB' ? 450 : 200);
            $qr = json_encode(['unit' => $barcode, 'src' => 'direct_bleed', 'bg' => $unitBg, 'comp' => $alias, 'exp' => $expDate]);

            $unitId = db_insert(
                "INSERT INTO blood_units
                 (unit_code, barcode, qr_data, donation_id, donor_id, component_id, is_component, collection_datetime, collection_staff_id, bag_type, anticoagulant_type, volume_ml, initial_blood_group, confirmed_blood_group, abo_group, rh_factor, group_status, testing_status, processing_status, inventory_status, storage_location_id, expiry_date, is_quarantined, quarantine_reason, approved_by, approved_at, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Replacement Bag', 'CPDA-1', ?, ?, ?, ?, ?, 'Confirmed', 'Approved', 'Not Applicable', 'Available', ?, ?, 0, NULL, ?, NOW(), ?)",
                [
                    $barcode, $barcode, $qr, $uDonId, $uDonorId, (int)$comp['id'], ($alias === 'WB' ? 0 : 1),
                    $uDt, $uid, $volSave, $unitBg, $unitBg, $abo, $rh, $locId, $expDate, $uid,
                    trim("Direct Bleed [{$alias}: {$status}] " . $notes)
                ]
            );
            bbms_apply_unit_screening_steps($unitId, $barcode, $unitBg, $uScr, 'Non-Reactive', $uid);
            if ($status !== 'Available') {
                db_exec("UPDATE blood_units SET inventory_status = ? WHERE id = ?", [$status, $unitId], 'si');
            }

            $uRow = db_fetch_one("SELECT bu.*, bc.code AS comp_code, bc.name AS comp_name, bc.default_price FROM blood_units bu INNER JOIN blood_components bc ON bc.id = bu.component_id WHERE bu.id = ?", [$unitId], 'i');
            $uRow['_alias'] = $alias;
            return $uRow;
        };

        $issuedUnits = [];
        $keptUnits = [];
        $subtotal = 0.0;
        $primaryDonorId = 0;
        $primaryDonId = 0;
        $primaryDonCode = '';

        foreach ($donorSpecs as $dIdx => $spec) {
            $dCode = next_document_number('donor');
            $dDob = date('Y-m-d', strtotime("-{$spec['donor_age']} years"));
            $thisDonorId = db_insert(
                "INSERT INTO donors (donor_code, full_name, gender, dob, mobile, address, city, blood_group, blood_group_confirmed, donor_type, registration_date, last_donation_date, next_eligible_date, total_donations, status, consent_signed, consent_date, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, 'Counter Replacement', 'Local', ?, 1, 'Replacement', CURDATE(), CURDATE(), DATE_ADD(CURDATE(), INTERVAL 90 DAY), 1, 'Active', 1, NOW(), ?, ?)",
                [$dCode, $spec['donor_name'], $spec['donor_sex'], $dDob, $spec['donor_phone'], $spec['donor_bg'], "Direct bleed for {$patientName}", $uid]
            );
            $thisDonCode = next_document_number('donation');
            $thisDonId = db_insert(
                "INSERT INTO donations (donation_code, donor_id, donation_date, donation_time, donation_type, collection_location, collection_staff_id, medical_officer_id, status, reaction_recorded, notes, created_by)
                 VALUES (?, ?, CURDATE(), ?, 'Replacement', 'Blood Bank Bleed Room', ?, ?, 'Collected', 1, ?, ?)",
                [$thisDonCode, $thisDonorId, $spec['issue_time'], $uid, $uid, $notes ?: "Direct replacement bleed for {$patientName}", $uid]
            );
            if ($dIdx === 0) {
                $primaryDonorId = $thisDonorId;
                $primaryDonId = $thisDonId;
                $primaryDonCode = $thisDonCode;
            }
            $usedSrcFirst = false;
            for ($q = 1; $q <= $spec['bags_qty']; $q++) {
                $u = $createUnit(
                    $spec['issued_component'],
                    'Issued',
                    $q,
                    $thisDonId,
                    $thisDonorId,
                    $spec['donor_bg'],
                    $spec['issue_dt'],
                    $spec['screening_method'],
                    $spec['volume_ml'],
                    $spec['bag_number'],
                    $usedSrcFirst
                );
                $price = bbms_calculate_unit_sale_price($u);
                $u['_sale_price'] = $price;
                $u['_donor_name'] = $spec['donor_name'];
                $u['_donor_age_sex'] = $spec['donor_age'] . ' Y / ' . $spec['donor_sex'];
                $u['_donor_bg'] = $spec['donor_bg'];
                $u['_vol_ml'] = $spec['volume_ml'];
                $u['_disp_bag'] = bbms_display_bag_no((string)$u['barcode']);
                $subtotal += $price;
                $issuedUnits[] = $u;
            }
        }

        $usedKeepFlag = true;
        foreach ($keptAliases as $kAlias) {
            $kQty = $keepQtyMap[$kAlias] ?? 1;
            for ($k = 1; $k <= $kQty; $k++) {
                $ku = $createUnit(
                    $kAlias,
                    'Available',
                    $k,
                    $primaryDonId,
                    $primaryDonorId,
                    $primarySpec['donor_bg'],
                    $primarySpec['issue_dt'],
                    $primarySpec['screening_method'],
                    null,
                    $primarySpec['bag_number'],
                    $usedKeepFlag
                );
                record_inventory_movement([
                    'blood_unit_id' => (int)$ku['id'],
                    'from_status' => null,
                    'to_status' => 'Available',
                    'from_location_id' => null,
                    'to_location_id' => (int)$ku['storage_location_id'],
                    'transaction_type' => 'Processing',
                    'reference_type' => 'direct_donor_issue',
                    'reference_id' => $primaryDonId,
                    'reference_code' => $primaryDonCode,
                    'reason' => "Remaining {$kAlias} from replacement donor {$donorName} added to Available Stock",
                ]);
                $keptUnits[] = $ku;
            }
        }

        // Request + Issue + Crossmatch + Overrides
        $firstCompId = (int)$issuedUnits[0]['component_id'];
        $issueQty = count($issuedUnits);
        $xmLabel = $crossmatchMode === 'without' ? 'Without Cross Match' : 'Cross Match Compatible';
        $reqCode = next_document_number('request');
        $reqId = db_insert(
            "INSERT INTO blood_requests (request_code, request_datetime, hospital_id, patient_id, blood_group, component_id, units_requested, units_fulfilled, required_datetime, priority, doctor_name, clinical_indication, special_requirements, requested_by_name, approval_status, status, approved_by, approved_at, remarks, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Routine', ?, 'Direct Replacement Donor Bleed', ?, ?, 'Approved', 'Fulfilled', ?, NOW(), ?, ?)",
            [$reqCode, $issueDt, $hospitalId, $patientId, $patientBg, $firstCompId, $issueQty, $issueQty, $issueDt, $doctorName, $xmLabel, $receiverName, $uid, $notes, $uid]
        );

        $issueCode = next_document_number('issue');
        $voucherNo = next_document_number('voucher');
        $issueId = db_insert(
            "INSERT INTO blood_issues (issue_code, voucher_number, request_id, patient_id, hospital_id, issue_datetime, issued_by, received_by, receiver_id_no, receiver_relation, transport_details, status, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Direct Replacement Bleed', 'Issued', ?)",
            [$issueCode, $voucherNo, $reqId, $patientId, $hospitalId, $issueDt, $uid, $receiverName, ($receiverPhone !== '' ? $receiverPhone : null), ($receiverRelation !== '' ? $receiverRelation : null), $notes]
        );
        bbms_apply_bill_party_to_issue($issueId, $bpCtx);

        $xmHours = max(1, (int)setting('crossmatch_validity_hours', 72));
        $ovCompMap = ['WB' => 'F.W.B', 'PCV' => 'PCV', 'FFP' => 'FFP', 'PLT' => 'PLT'];

        foreach ($issuedUnits as $iu) {
            $iuId = (int)$iu['id'];
            $iuBg = (string)($iu['confirmed_blood_group'] ?: $iu['_donor_bg']);
            $iuDonorName = (string)$iu['_donor_name'];
            $iuAgeSex = (string)$iu['_donor_age_sex'];
            $iuDispBag = (string)$iu['_disp_bag'];
            $iuVolMl = $iu['_vol_ml'];
            $xmId = null;
            if ($crossmatchMode === 'compatible') {
                $xmCode = next_document_number('crossmatch');
                $validUntil = date('Y-m-d H:i:s', strtotime("+{$xmHours} hours"));
                $xmId = db_insert(
                    "INSERT INTO crossmatch_records (crossmatch_code, request_id, patient_id, blood_unit_id, donor_blood_group, patient_blood_group, test_method, test_datetime, valid_until, technician_id, result, reviewer_id, approved_by, approved_at, is_valid, remarks)
                     VALUES (?, ?, ?, ?, ?, ?, 'Cross Match Compatible', NOW(), ?, ?, 'Compatible', ?, ?, NOW(), 1, 'Recorded during Direct Bleed & Issue')",
                    [$xmCode, $reqId, $patientId, $iuId, $iuBg, $patientBg, $validUntil, $uid, $uid, $uid]
                );
            }
            db_insert(
                "INSERT INTO blood_issue_items (issue_id, blood_unit_id, crossmatch_id, component_id, blood_group, unit_barcode, quantity, expiry_date)
                 VALUES (?, ?, ?, ?, ?, ?, 1, ?)",
                [$issueId, $iuId, $xmId, (int)$iu['component_id'], $iuBg, (string)$iu['barcode'], (string)$iu['expiry_date']]
            );
            bbms_save_issue_donor_override($issueId, $iuId, [
                'donor_name' => $iuDonorName,
                'donor_age_sex' => $iuAgeSex,
                'donor_blood_group' => $iuBg,
                'bag_number' => $iuDispBag,
                'component_label' => $ovCompMap[$iu['_alias']] ?? 'F.W.B',
                'volume_ml' => $iuVolMl,
            ]);
            record_inventory_movement([
                'blood_unit_id' => $iuId,
                'from_status' => 'Available',
                'to_status' => 'Issued',
                'from_location_id' => (int)$iu['storage_location_id'],
                'to_location_id' => null,
                'transaction_type' => 'Issue',
                'reference_type' => 'direct_donor_issue',
                'reference_id' => $issueId,
                'reference_code' => $issueCode,
                'reason' => "Direct replacement donor ({$iuDonorName}) {$iu['_alias']} issued to {$patientName} ({$xmLabel})",
            ]);
        }

        // Deduct Consumables inside the same atomic transaction
        $consUsedList = bbms_deduct_consumables_for_issue($post['consumable_qty'] ?? [], "Direct Bleed & Issue ({$issueCode}) for {$patientName}", $uid);

        // Billing & Payment
        $billCalc = bbms_compute_issue_billing($subtotal, $post, $paymentMethod, $paidAmount);
        $invSubtotal = $billCalc['inv_subtotal'];
        $invDiscount = $billCalc['inv_discount'];
        $netTotal = $billCalc['net_total'];
        $isDueMode = $billCalc['is_due'];
        $actualPaid = $billCalc['actual_paid'];
        $balance = $billCalc['balance'];
        $invStatus = $billCalc['status'];
        $allDonorNames = implode(', ', array_values(array_unique(array_column($donorSpecs, 'donor_name'))));
        $invNotes = trim(($isDueMode ? '[Payment: Due] ' : "[Payment: {$paymentMethod}] ") . "Direct Bleed ({$allDonorNames}) " . $notes);

        $invNo = next_document_number('invoice');
        $invId = db_insert(
            "INSERT INTO invoices (invoice_number, invoice_date, hospital_id, patient_id, request_id, issue_id, subtotal, discount_amount, tax_amount, total_amount, paid_amount, balance_amount, status, notes, created_by)
             VALUES (?, CURDATE(), ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)",
            [$invNo, $hospitalId, $patientId, $reqId, $issueId, $invSubtotal, $invDiscount, $netTotal, $actualPaid, $balance, $invStatus, $invNotes, $uid]
        );
        foreach ($issuedUnits as $iu) {
            $dispBag = (string)($iu['_disp_bag'] ?? bbms_display_bag_no((string)$iu['barcode']));
            $iuBgItem = (string)($iu['_donor_bg'] ?? $donorBg);
            $bagDescPart = $dispBag !== '' ? " - Bag {$dispBag}" : '';
            db_insert(
                "INSERT INTO invoice_items (invoice_id, item_type, description, blood_unit_id, quantity, unit_price, line_total)
                 VALUES (?, 'Blood Unit', ?, ?, 1, ?, ?)",
                [$invId, "Direct Bleed {$iu['comp_name']} ({$iuBgItem}){$bagDescPart}", (int)$iu['id'], $iu['_sale_price'], $iu['_sale_price']]
            );
        }
        if ($actualPaid > 0) {
            $rcptNo = next_document_number('receipt');
            db_insert(
                "INSERT INTO payments (receipt_number, invoice_id, hospital_id, payment_date, payment_method, amount, payment_type, notes, received_by, status)
                 VALUES (?, ?, ?, CURDATE(), ?, ?, 'Invoice Payment', ?, ?, 'Completed')",
                [$rcptNo, $invId, $hospitalId, $paymentMethod, $actualPaid, "Direct Bleed & Issue ({$issueCode})", $uid]
            );
        }

        audit_log('DIRECT_DONOR_ISSUE_COMPLETED', 'blood_issues', $issueId, $issueCode, null, [
            'donor' => $donorName,
            'issued' => $issuedAliases,
            'kept_in_stock' => $keptAliases,
            'consumables' => $consUsedList,
            'total' => $netTotal,
            'paid' => $actualPaid,
            'due' => $balance,
        ]);
        db_commit();
        return [
            'issue_id' => $issueId,
            'issue_code' => $issueCode,
            'issued_count' => count($issuedUnits),
            'kept_count' => count($keptUnits),
            'kept_labels' => $keptAliases,
            'consumables' => $consUsedList,
            'xm_label' => $xmLabel,
            'balance' => $balance,
        ];
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}

/**
 * Ensure Lab Register tables exist (lab_test_entries & lab_expenses).
 */
function bbms_lab_register_ensure(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    db_exec(
        "CREATE TABLE IF NOT EXISTS `lab_test_entries` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `entry_date` DATE NOT NULL,
            `entry_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `shift_id` INT UNSIGNED DEFAULT NULL,
            `slip_no` VARCHAR(40) NOT NULL,
            `patient_name` VARCHAR(160) NOT NULL,
            `age_sex` VARCHAR(40) NOT NULL DEFAULT '',
            `test_procedure` VARCHAR(200) NOT NULL,
            `ref_by` VARCHAR(120) NOT NULL DEFAULT '',
            `dr_name` VARCHAR(120) NOT NULL DEFAULT '',
            `payment_status` ENUM('Paid','Due','Partial','Online') NOT NULL DEFAULT 'Paid',
            `total_fee` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `received_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `due_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `share_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `share_paid` TINYINT(1) NOT NULL DEFAULT 0,
            `dr_share_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `dr_share_paid` TINYINT(1) NOT NULL DEFAULT 0,
            `notes` VARCHAR(255) NOT NULL DEFAULT '',
            `created_by` INT UNSIGNED DEFAULT NULL,
            `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_lab_entry_date` (`entry_date`, `is_deleted`),
            KEY `idx_lab_entry_shift` (`shift_id`, `is_deleted`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    db_exec(
        "CREATE TABLE IF NOT EXISTS `lab_expenses` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `expense_date` DATE NOT NULL,
            `expense_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `shift_id` INT UNSIGNED DEFAULT NULL,
            `description` VARCHAR(220) NOT NULL,
            `amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `payment_status` ENUM('Paid','Due','Online') NOT NULL DEFAULT 'Paid',
            `created_by` INT UNSIGNED DEFAULT NULL,
            `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_lab_exp_date` (`expense_date`, `is_deleted`),
            KEY `idx_lab_exp_shift` (`shift_id`, `is_deleted`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $entryCol = db_fetch_one("SHOW COLUMNS FROM `lab_test_entries` LIKE 'payment_status'");
    if ($entryCol && stripos((string)($entryCol['Type'] ?? ''), 'Online') === false) {
        db_exec("ALTER TABLE `lab_test_entries` MODIFY COLUMN `payment_status` ENUM('Paid','Due','Partial','Online') NOT NULL DEFAULT 'Paid'");
    }
    $expCol = db_fetch_one("SHOW COLUMNS FROM `lab_expenses` LIKE 'payment_status'");
    if ($expCol && (stripos((string)($expCol['Type'] ?? ''), 'Online') === false || stripos((string)($expCol['Type'] ?? ''), 'Settled') === false)) {
        db_exec("ALTER TABLE `lab_expenses` MODIFY COLUMN `payment_status` ENUM('Paid','Due','Online','Settled') NOT NULL DEFAULT 'Paid'");
    }
    if (!db_fetch_one("SHOW COLUMNS FROM `lab_test_entries` LIKE 'dr_share_amount'")) {
        db_exec("ALTER TABLE `lab_test_entries` ADD COLUMN `dr_share_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `share_paid`");
    }
    if (!db_fetch_one("SHOW COLUMNS FROM `lab_test_entries` LIKE 'dr_share_paid'")) {
        db_exec("ALTER TABLE `lab_test_entries` ADD COLUMN `dr_share_paid` TINYINT(1) NOT NULL DEFAULT 0 AFTER `dr_share_amount`");
    }
}

/**
 * Fetch Lab Register test entries, expenses, and calculated totals for a date or shift window.
 */
function bbms_lab_get_summary(string $dateYmd, ?string $sinceDt = null, ?string $untilDt = null, ?int $shiftId = null): array
{
    bbms_lab_register_ensure();

    $buildWhere = function (string $alias, string $dateCol, string $dtCol) use ($dateYmd, $sinceDt, $untilDt, $shiftId): array {
        if ($shiftId !== null && $shiftId > 0 && $sinceDt !== null && $sinceDt !== '') {
            if ($untilDt !== null && $untilDt !== '') {
                return [
                    "({$alias}.shift_id = ? OR ({$alias}.{$dtCol} >= ? AND {$alias}.{$dtCol} <= ?))",
                    [$shiftId, $sinceDt, $untilDt],
                ];
            }
            return [
                "({$alias}.shift_id = ? OR {$alias}.{$dtCol} >= ?)",
                [$shiftId, $sinceDt],
            ];
        }
        if ($sinceDt !== null && $sinceDt !== '') {
            if ($untilDt !== null && $untilDt !== '') {
                return ["{$alias}.{$dtCol} >= ? AND {$alias}.{$dtCol} <= ?", [$sinceDt, $untilDt]];
            }
            return ["{$alias}.{$dtCol} >= ?", [$sinceDt]];
        }
        return ["{$alias}.{$dateCol} = ?", [$dateYmd]];
    };

    [$entWhere, $entParams] = $buildWhere('l', 'entry_date', 'entry_datetime');
    $entries = db_fetch_all(
        "SELECT l.*, COALESCE(u.full_name, 'Staff') AS staff_name
         FROM lab_test_entries l
         LEFT JOIN users u ON u.id = l.created_by
         WHERE l.is_deleted = 0 AND {$entWhere}
         ORDER BY l.id ASC",
        $entParams
    );

    [$expWhere, $expParams] = $buildWhere('le', 'expense_date', 'expense_datetime');
    $expenses = db_fetch_all(
        "SELECT le.*, COALESCE(u.full_name, 'Staff') AS staff_name
         FROM lab_expenses le
         LEFT JOIN users u ON u.id = le.created_by
         WHERE le.is_deleted = 0 AND {$expWhere}
         ORDER BY le.id ASC",
        $expParams
    );

    $totals = [
        'entry_count' => count($entries),
        'total_fee' => 0.0,
        'received_amount' => 0.0,
        'cash_received' => 0.0,
        'online_received' => 0.0,
        'due_amount' => 0.0,
        'share_total' => 0.0,
        'share_paid' => 0.0,
        'share_due' => 0.0,
        'dr_share_total' => 0.0,
        'dr_share_paid' => 0.0,
        'dr_share_due' => 0.0,
        'expense_paid' => 0.0,
        'expense_online' => 0.0,
        'expense_due' => 0.0,
        'expense_total' => 0.0,
        'total_lenay_hain' => 0.0,
        'total_denay_hain' => 0.0,
        'online_net' => 0.0,
        'final_amount' => 0.0,
    ];

    foreach ($entries as $e) {
        $totals['total_fee'] += (float)$e['total_fee'];
        $rec = (float)$e['received_amount'];
        $totals['received_amount'] += $rec;
        if (($e['payment_status'] ?? 'Paid') === 'Online') {
            $totals['online_received'] += $rec;
        } else {
            $totals['cash_received'] += $rec;
        }
        $totals['due_amount'] += (float)$e['due_amount'];
        $sh = (float)$e['share_amount'];
        $totals['share_total'] += $sh;
        $shState = (int)($e['share_paid'] ?? 0);
        if ($shState === 1) {
            $totals['share_paid'] += $sh;
        } elseif ($shState === 0) {
            $totals['share_due'] += $sh;
        }
        // $shState === 2 means Settled Later on another date/shift or Online: neither due here nor deducted from this sheet's cash.

        $dsh = (float)($e['dr_share_amount'] ?? 0);
        $totals['dr_share_total'] += $dsh;
        $dshState = (int)($e['dr_share_paid'] ?? 0);
        if ($dshState === 1) {
            $totals['dr_share_paid'] += $dsh;
        } elseif ($dshState === 0) {
            $totals['dr_share_due'] += $dsh;
        }
    }

    foreach ($expenses as $ex) {
        $amt = (float)$ex['amount'];
        $exStat = $ex['payment_status'] ?? 'Paid';
        if ($exStat === 'Settled') {
            // Settled on a later date/shift: excluded from original sheet's cash out and due.
            continue;
        }
        $totals['expense_total'] += $amt;
        if ($exStat === 'Due') {
            $totals['expense_due'] += $amt;
        } elseif ($exStat === 'Online') {
            $totals['expense_online'] += $amt;
        } else {
            $totals['expense_paid'] += $amt;
        }
    }

    $totals['total_lenay_hain'] = round($totals['due_amount'], 2);
    $totals['total_denay_hain'] = round($totals['share_due'] + $totals['dr_share_due'] + $totals['expense_due'], 2);
    $totals['online_net'] = round($totals['online_received'] - $totals['expense_online'], 2);
    $totals['final_amount'] = round($totals['cash_received'] - $totals['expense_paid'] - $totals['share_paid'] - $totals['dr_share_paid'], 2);

    $todayMax = db_fetch_one(
        "SELECT MAX(CAST(slip_no AS UNSIGNED)) AS max_num
         FROM lab_test_entries
         WHERE is_deleted = 0 AND entry_date = ?",
        [$dateYmd],
        's'
    );
    $nextSlip = (string)(((int)($todayMax['max_num'] ?? 0)) + 1);

    return [
        'entries' => $entries,
        'expenses' => $expenses,
        'totals' => $totals,
        'next_slip_no' => $nextSlip,
    ];
}

/**
 * Deduct selected consumables inside an active blood-issue DB transaction.
 */
function bbms_deduct_consumables_for_issue($consPost, string $noteText, int $uid): array
{
    $consUsedList = [];
    if (!is_array($consPost)) {
        return $consUsedList;
    }
    foreach ($consPost as $cItemId => $cQtyRaw) {
        $cItemId = (int)$cItemId;
        $cQty = (int)$cQtyRaw;
        if ($cItemId <= 0 || $cQty <= 0) {
            continue;
        }
        $cRow = db_fetch_one("SELECT * FROM consumable_items WHERE id = ? AND is_deleted = 0 FOR UPDATE", [$cItemId], 'i');
        if (!$cRow) {
            continue;
        }
        $oldQ = (int)$cRow['quantity'];
        if ($cQty > $oldQ) {
            throw new RuntimeException("Not enough '{$cRow['item_name']}' in Consumables stock (Requested: {$cQty}, In Stock: {$oldQ}).");
        }
        $newQ = $oldQ - $cQty;
        db_exec("UPDATE consumable_items SET quantity = ? WHERE id = ?", [$newQ, $cItemId], 'ii');
        db_insert(
            "INSERT INTO consumable_movements (consumable_id, movement_type, qty_change, qty_after, notes, user_id)
             VALUES (?, 'Used', ?, ?, ?, ?)",
            [$cItemId, -$cQty, $newQ, $noteText, $uid]
        );
        $consUsedList[] = $cRow['item_name'] . ' x' . $cQty;
    }
    return $consUsedList;
}

/**
 * Reconstruct exact Opening & Closing stock snapshots for a shift/day window
 * when stored JSON snapshots are absent (e.g. unlogged shifts or past calendar views).
 */
function bbms_resolve_window_stock_snaps(
    array $stockNow,
    $openSnapJson,
    $closeSnapJson,
    array $groupMovement,
    ?string $untilDt = null,
    bool $skipReconstruct = false
): array {
    $openSnap = !empty($openSnapJson) ? (is_array($openSnapJson) ? $openSnapJson : (json_decode((string)$openSnapJson, true) ?: null)) : null;
    $closeSnap = !empty($closeSnapJson) ? (is_array($closeSnapJson) ? $closeSnapJson : (json_decode((string)$closeSnapJson, true) ?: null)) : null;

    if (!$closeSnap) {
        $closeSnap = $stockNow;
        $nowStr = date('Y-m-d H:i:s');
        if (!$skipReconstruct && $untilDt !== null && $untilDt !== '' && $untilDt < $nowStr) {
            $afterStart = date('Y-m-d H:i:s', strtotime($untilDt) + 1);
            if ($afterStart <= $nowStr) {
                $afterSummary = bbms_get_daily_working_summary(substr($afterStart, 0, 10), null, $afterStart, $nowStr, 0.0);
                $afterGm = $afterSummary['group_movement'] ?? [];
                $sumReady = 0;
                foreach (get_blood_groups() as $bg) {
                    $aIn = (int)($afterGm[$bg]['in'] ?? 0);
                    $aOut = (int)($afterGm[$bg]['out'] ?? 0);
                    $aDisc = (int)($afterGm[$bg]['discard'] ?? 0);
                    $val = max(0, (int)($stockNow['groups'][$bg] ?? 0) - $aIn + $aOut + $aDisc);
                    $closeSnap['groups'][$bg] = $val;
                    $sumReady += $val;
                }
                $aFfpIn = (int)($afterGm['FFP']['in'] ?? 0);
                $aFfpOut = (int)($afterGm['FFP']['out'] ?? 0);
                $aFfpDisc = (int)($afterGm['FFP']['discard'] ?? 0);
                $closeSnap['ffp'] = max(0, (int)($stockNow['ffp'] ?? 0) - $aFfpIn + $aFfpOut + $aFfpDisc);
                $closeSnap['total_ready'] = $sumReady + $closeSnap['ffp'];
            }
        }
    }

    if (!$openSnap) {
        $openSnap = $closeSnap;
        if (!$skipReconstruct) {
            $sumOpenReady = 0;
            foreach (get_blood_groups() as $bg) {
                $wIn = (int)($groupMovement[$bg]['in'] ?? 0);
                $wOut = (int)($groupMovement[$bg]['out'] ?? 0);
                $wDisc = (int)($groupMovement[$bg]['discard'] ?? 0);
                $val = max(0, (int)($closeSnap['groups'][$bg] ?? 0) - $wIn + $wOut + $wDisc);
                $openSnap['groups'][$bg] = $val;
                $sumOpenReady += $val;
            }
            $wFfpIn = (int)($groupMovement['FFP']['in'] ?? 0);
            $wFfpOut = (int)($groupMovement['FFP']['out'] ?? 0);
            $wFfpDisc = (int)($groupMovement['FFP']['discard'] ?? 0);
            $openSnap['ffp'] = max(0, (int)($closeSnap['ffp'] ?? 0) - $wFfpIn + $wFfpOut + $wFfpDisc);
            $openSnap['total_ready'] = $sumOpenReady + $openSnap['ffp'];
        }
    }

    return ['open' => $openSnap, 'close' => $closeSnap];
}

/**
 * Compute per-consumable Opening, In (+), Used (-), and Ready Balance for a window.
 */
function bbms_get_consumables_window_summary(array $consumableItems, array $consumableMovements, ?string $untilDt = null): array
{
    $byId = [];
    foreach ($consumableMovements as $cm) {
        $cid = (int)$cm['consumable_id'];
        if (!isset($byId[$cid])) {
            $byId[$cid] = ['open' => 0, 'in' => 0, 'used' => 0, 'close' => 0];
        }
        $chg = (int)$cm['qty_change'];
        if ($chg >= 0) {
            $byId[$cid]['in'] += $chg;
        } else {
            $byId[$cid]['used'] += abs($chg);
        }
    }

    $afterNet = [];
    $nowStr = date('Y-m-d H:i:s');
    if ($untilDt !== null && $untilDt !== '' && $untilDt < $nowStr) {
        $rows = db_fetch_all(
            "SELECT consumable_id, COALESCE(SUM(qty_change), 0) AS net_after FROM consumable_movements WHERE created_at > ? GROUP BY consumable_id",
            [$untilDt],
            's'
        );
        foreach ($rows as $r) {
            $afterNet[(int)$r['consumable_id']] = (int)$r['net_after'];
        }
    }

    foreach ($consumableItems as $ci) {
        $cid = (int)$ci['id'];
        if (!isset($byId[$cid])) {
            $byId[$cid] = ['open' => 0, 'in' => 0, 'used' => 0, 'close' => 0];
        }
        $closeQty = max(0, (int)$ci['quantity'] - ($afterNet[$cid] ?? 0));
        $inQty = $byId[$cid]['in'];
        $usedQty = $byId[$cid]['used'];
        $byId[$cid]['close'] = $closeQty;
        $byId[$cid]['open'] = max(0, $closeQty - $inQty + $usedQty);
    }

    return $byId;
}

/**
 * Operational Live Activity & History Feed sourced from audit_logs for Quick Issue sidebar and Activity History page.
 */
function bbms_get_live_activity_feed(array $filters = [], int $limit = 60): array
{
    bbms_ensure_issue_donor_overrides_table();
    $limit = max(1, min(500, $limit));
    $ignoredActions = ['LOGIN_SUCCESS', 'LOGIN_FAILED', 'LOGIN_BLOCKED', 'LOGOUT', 'EXPORT_CSV', 'ACCESS_DENIED'];
    $phIgnore = implode(',', array_fill(0, count($ignoredActions), '?'));

    $where = ["al.action NOT IN ({$phIgnore})"];
    $params = $ignoredActions;

    $dateFrom = trim((string)($filters['from'] ?? ''));
    $dateTo = trim((string)($filters['to'] ?? ''));
    $userFilter = trim((string)($filters['user'] ?? ''));
    $qFilter = trim((string)($filters['q'] ?? ''));
    $catFilter = trim((string)($filters['category'] ?? ''));

    if ($dateFrom !== '') {
        $where[] = "DATE(al.created_at) >= ?";
        $params[] = $dateFrom;
    }
    if ($dateTo !== '') {
        $where[] = "DATE(al.created_at) <= ?";
        $params[] = $dateTo;
    }
    if ($userFilter !== '') {
        $where[] = "(al.username = ? OR COALESCE(u.full_name, '') = ?)";
        $params[] = $userFilter;
        $params[] = $userFilter;
    }
    if ($qFilter !== '') {
        $like = '%' . $qFilter . '%';
        $where[] = "(al.action LIKE ? OR COALESCE(al.record_ref, '') LIKE ? OR COALESCE(al.reason, '') LIKE ? OR COALESCE(al.new_values, '') LIKE ? OR COALESCE(al.username, '') LIKE ? OR COALESCE(u.full_name, '') LIKE ?)";
        array_push($params, $like, $like, $like, $like, $like, $like);
    }

    $fetchLimit = $catFilter !== '' ? min(800, $limit * 4) : $limit;
    $sql = "SELECT al.*, COALESCE(NULLIF(u.full_name, ''), NULLIF(al.username, ''), 'System') AS actor_name
            FROM audit_logs al
            LEFT JOIN users u ON u.id = al.user_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY al.id DESC
            LIMIT {$fetchLimit}";
    $rawRows = db_fetch_all($sql, $params);

    // Enrich blood_issues records in 1 batch query so Live Activity shows bold Patient/Party, Blood Group, Product (FFP/WB/PCV), and Bill/Paid/Due
    $issueIds = [];
    foreach ($rawRows as $rr) {
        if (($rr['module'] ?? '') === 'blood_issues' && (int)($rr['record_id'] ?? 0) > 0) {
            $issueIds[] = (int)$rr['record_id'];
        }
    }
    $issueIds = array_values(array_unique($issueIds));
    $issueMetaMap = [];
    if (!empty($issueIds)) {
        $phIss = implode(',', array_fill(0, count($issueIds), '?'));
        $issRows = db_fetch_all(
            "SELECT bi.id, bi.issue_code, bi.voucher_number,
                    p.full_name AS patient_name, h.hospital_name,
                    inv.total_amount, inv.paid_amount, inv.balance_amount, inv.status AS inv_status
             FROM blood_issues bi
             LEFT JOIN patients p ON p.id = bi.patient_id
             LEFT JOIN hospitals h ON h.id = bi.hospital_id
             LEFT JOIN invoices inv ON inv.issue_id = bi.id AND inv.is_deleted = 0
             WHERE bi.id IN ({$phIss})",
            $issueIds
        );
        foreach ($issRows as $ir) {
            $ir['items'] = [];
            $issueMetaMap[(int)$ir['id']] = $ir;
        }
        $issItemRows = db_fetch_all(
            "SELECT bii.issue_id, bii.blood_group, bii.unit_barcode, bc.short_code AS comp_code,
                    bu.volume_ml, ido.component_label AS ov_comp, ido.donor_blood_group AS ov_bg
             FROM blood_issue_items bii
             INNER JOIN blood_components bc ON bc.id = bii.component_id
             LEFT JOIN blood_units bu ON bu.id = bii.blood_unit_id
             LEFT JOIN issue_unit_donor_overrides ido ON ido.issue_id = bii.issue_id AND ido.blood_unit_id = bii.blood_unit_id
             WHERE bii.issue_id IN ({$phIss})
             ORDER BY bii.id ASC",
            $issueIds
        );
        foreach ($issItemRows as $ii) {
            $iidKey = (int)$ii['issue_id'];
            if (isset($issueMetaMap[$iidKey])) {
                $issueMetaMap[$iidKey]['items'][] = $ii;
            }
        }
    }

    $classify = static function (string $action, string $module): array {
        $a = strtoupper($action);
        if (str_contains($a, 'RETURN') || $a === 'ISSUE_RETURNED') {
            return ['cat' => 'returns', 'label' => 'Return', 'badge' => 'bg-warning text-dark'];
        }
        if (str_contains($a, 'DELETE') || str_contains($a, 'VOID') || str_contains($a, 'DISCARD') || str_contains($a, 'CANCEL') || str_contains($a, 'EDITED')) {
            return ['cat' => 'edits_deletes', 'label' => (str_contains($a, 'EDITED') ? 'Edited' : 'Deleted / Void'), 'badge' => 'bg-dark text-white'];
        }
        if (in_array($a, ['QUICK_ISSUE_COMPLETED', 'DIRECT_DONOR_ISSUE_COMPLETED', 'UNIT_RESERVED'], true)) {
            return ['cat' => 'stock_out', 'label' => ($a === 'DIRECT_DONOR_ISSUE_COMPLETED' ? 'Direct Bleed' : 'Stock Out'), 'badge' => 'bg-danger-subtle text-danger border border-danger-subtle'];
        }
        if ($a === 'SEPARATION_ONLY_RECORDED') {
            return ['cat' => 'stock_out', 'label' => 'Separation', 'badge' => 'bg-info-subtle text-dark border border-info-subtle'];
        }
        if (in_array($a, ['BULK_STOCK_PURCHASE', 'QUICK_DONATE_COMPLETED', 'PENDING_STOCK_APPROVED', 'DONOR_GROUPING_REGISTERED', 'CONSUMABLE_CREATED', 'CONSUMABLE_STOCK_ADD'], true)) {
            return ['cat' => 'stock_in', 'label' => ($a === 'BULK_STOCK_PURCHASE' ? 'Stock In (Buy)' : 'Stock In'), 'badge' => 'bg-primary-subtle text-primary border border-primary-subtle'];
        }
        if (str_contains($a, 'PAYMENT') || str_contains($a, 'KHATA') || str_contains($a, 'COLLECT') || str_contains($a, 'SETTLED') || str_contains($a, 'SHARE_PAID') || str_contains($a, 'EXPENSE')) {
            return ['cat' => 'payments', 'label' => (str_contains($a, 'EXPENSE') || str_contains($a, 'SETTLED') || str_contains($a, 'SHARE') ? 'Pay / Expense' : 'Receipt / Due'), 'badge' => 'bg-success-subtle text-success border border-success-subtle'];
        }
        if (str_starts_with($a, 'LAB_') || str_starts_with($a, 'SHIFT_')) {
            return ['cat' => 'lab_shift', 'label' => (str_starts_with($a, 'SHIFT_') ? 'Shift' : 'Lab'), 'badge' => 'bg-secondary-subtle text-dark border'];
        }
        if ($a === 'HOSPITAL_CREATED') {
            return ['cat' => 'other', 'label' => 'Party Created', 'badge' => 'bg-light text-dark border'];
        }
        return ['cat' => 'other', 'label' => ucwords(strtolower(str_replace('_', ' ', $a))), 'badge' => 'bg-light text-dark border'];
    };

    $items = [];
    foreach ($rawRows as $r) {
        $meta = $classify((string)$r['action'], (string)$r['module']);
        if ($catFilter !== '' && $meta['cat'] !== $catFilter) {
            continue;
        }
        $summaryParts = [];
        $newArr = json_decode((string)($r['new_values'] ?? ''), true);
        if (is_array($newArr)) {
            foreach ($newArr as $k => $v) {
                if (is_scalar($v) && (string)$v !== '') {
                    $label = ucwords(str_replace('_', ' ', (string)$k));
                    $summaryParts[] = $label . ': ' . (string)$v;
                } elseif (is_array($v) && !empty($v)) {
                    $summaryParts[] = ucwords(str_replace('_', ' ', (string)$k)) . ': ' . implode(', ', array_map('strval', $v));
                }
            }
        }
        if (!empty($r['reason'])) {
            $summaryParts[] = (string)$r['reason'];
        }
        $actionTitle = ($r['action'] === 'HOSPITAL_CREATED')
            ? 'Party Created'
            : ucwords(strtolower(str_replace('_', ' ', (string)$r['action'])));
        $ref = trim((string)($r['record_ref'] ?? ''));
        $recId = (int)($r['record_id'] ?? 0);
        if ($r['action'] === 'PATIENT_CREATED' && empty($summaryParts) && $recId > 0) {
            $ptHistRow = db_fetch_one("SELECT full_name, blood_group, gender, age_years FROM patients WHERE id = ? LIMIT 1", [$recId], 'i');
            if ($ptHistRow) {
                $summaryParts[] = 'Name: ' . (string)$ptHistRow['full_name'];
                if (!empty($ptHistRow['blood_group'])) $summaryParts[] = 'Group: ' . (string)$ptHistRow['blood_group'];
                if (!empty($ptHistRow['gender'])) $summaryParts[] = (string)$ptHistRow['gender'] . ((int)$ptHistRow['age_years'] > 0 ? ' (' . (int)$ptHistRow['age_years'] . 'y)' : '');
            }
        }
        $isIssueLink = ($r['module'] === 'blood_issues' && $recId > 0 && in_array($r['action'], ['QUICK_ISSUE_COMPLETED', 'DIRECT_DONOR_ISSUE_COMPLETED', 'REPORT_PARTY_DETAILS_SAVED'], true));

        $partyName = '';
        $partySub = '';
        $qtyCount = 0;
        $unitBadges = [];
        $compBadges = [];
        $amtTotal = null;
        $amtDue = 0.0;
        $payLabel = '';

        if ($isIssueLink && isset($issueMetaMap[$recId])) {
            $im = $issueMetaMap[$recId];
            $partyName = trim((string)($im['patient_name'] ?: ($im['hospital_name'] ?: '')));
            if (!empty($im['hospital_name']) && strcasecmp($partyName, (string)$im['hospital_name']) !== 0) {
                $partySub = (string)$im['hospital_name'];
            }
            $amtTotal = isset($im['total_amount']) ? (float)$im['total_amount'] : null;
            $amtDue = isset($im['balance_amount']) ? (float)$im['balance_amount'] : 0.0;
            $payLabel = (string)($im['inv_status'] ?? '');
            $issItems = $im['items'] ?? [];
            $qtyCount = count($issItems);
            $bgGrouped = [];
            $compGrouped = [];
            foreach ($issItems as $it) {
                $uBg = trim((string)(!empty($it['ov_bg']) ? $it['ov_bg'] : $it['blood_group']));
                $uComp = trim((string)(!empty($it['ov_comp']) ? $it['ov_comp'] : $it['comp_code']));
                if ($uBg !== '') {
                    $bgGrouped[$uBg] = ($bgGrouped[$uBg] ?? 0) + 1;
                }
                if ($uComp !== '') {
                    $compGrouped[$uComp] = ($compGrouped[$uComp] ?? 0) + 1;
                }
            }
            foreach ($bgGrouped as $gCd => $gC) {
                $unitBadges[] = ['bg' => $gCd, 'count' => $gC];
            }
            foreach ($compGrouped as $cCd => $cC) {
                $isFfpComp = (strcasecmp($cCd, 'FFP') === 0);
                $compBadges[] = [
                    'label' => ($cC > 1 ? $cC . 'x ' : '') . 'Iss: ' . $cCd,
                    'cls' => $isFfpComp
                        ? 'bbms-bg-ffp'
                        : 'bg-danger-subtle text-danger border border-danger-subtle',
                ];
            }
            if (!empty($im['items'])) {
                $prodWords = [];
                foreach ($compGrouped as $cCd => $cC) {
                    $prodWords[] = $cC . 'x ' . $cCd;
                }
                $bgWords = [];
                foreach ($bgGrouped as $gCd => $gC) {
                    $bgWords[] = format_blood_group($gCd);
                }
                $summaryParts = array_filter([
                    $partyName !== '' ? $partyName . ($partySub !== '' ? ' (' . $partySub . ')' : '') : '',
                    !empty($prodWords) ? implode(', ', $prodWords) : '',
                    !empty($bgWords) ? implode(', ', $bgWords) : '',
                    $amtTotal !== null ? 'Total: ' . format_money($amtTotal) : '',
                    $amtDue > 0.009 ? 'Due: ' . format_money($amtDue) : ($amtTotal !== null ? 'Paid' : ''),
                ]);
            }
        } elseif ($r['action'] === 'SEPARATION_ONLY_RECORDED' && is_array($newArr)) {
            $partyName = trim((string)($newArr['hospital'] ?? 'Separation Service'));
            $qtyCount = (int)($newArr['qty'] ?? 1);
            $sepBg = trim((string)($newArr['blood_group'] ?? ($newArr['bg'] ?? '')));
            if ($sepBg !== '') {
                $unitBadges[] = ['bg' => $sepBg, 'count' => $qtyCount ?: 1];
            }
            $issRaw = $newArr['issued'] ?? '';
            $issList = is_array($issRaw) ? implode(', ', array_filter(array_map('strval', $issRaw))) : trim((string)$issRaw);
            $resRaw = $newArr['reserved'] ?? '';
            $resList = is_array($resRaw) ? implode(', ', array_filter(array_map('strval', $resRaw))) : trim((string)$resRaw);
            if ($issList !== '' && strcasecmp($issList, 'None') !== 0) {
                $compBadges[] = ['label' => 'Iss: ' . $issList, 'cls' => 'bg-danger-subtle text-danger border border-danger-subtle'];
            }
            if ($resList !== '' && strcasecmp($resList, 'None') !== 0) {
                $compBadges[] = ['label' => 'Res: ' . $resList, 'cls' => 'bg-success-subtle text-success border border-success-subtle'];
            }
            if (isset($newArr['fee'])) {
                $amtTotal = (float)$newArr['fee'];
            }
            $payLabel = (string)($newArr['payment'] ?? '');
            if (stripos($payLabel, 'Due') !== false && $amtTotal !== null) {
                $amtDue = $amtTotal;
            }
        } elseif (is_array($newArr)) {
            foreach (['supplier', 'vendor', 'party', 'patient', 'patient_name', 'hospital', 'donor'] as $pk) {
                if (!empty($newArr[$pk]) && is_scalar($newArr[$pk])) {
                    $partyName = trim((string)$newArr[$pk]);
                    break;
                }
            }
            foreach (['blood_group', 'bg'] as $bk) {
                if (!empty($newArr[$bk]) && is_scalar($newArr[$bk])) {
                    $unitBadges[] = ['bg' => trim((string)$newArr[$bk]), 'count' => 1];
                    break;
                }
            }
            foreach (['amount', 'cost', 'total', 'fee'] as $ak) {
                if (isset($newArr[$ak]) && is_numeric($newArr[$ak])) {
                    $amtTotal = (float)$newArr[$ak];
                    break;
                }
            }
            if (!empty($newArr['method']) && is_scalar($newArr['method'])) {
                $payLabel = (string)$newArr['method'];
            }
        }

        $items[] = [
            'id' => (int)$r['id'],
            'created_at' => (string)$r['created_at'],
            'actor' => (string)$r['actor_name'],
            'action' => (string)$r['action'],
            'action_title' => $actionTitle,
            'module' => (string)$r['module'],
            'category' => $meta['cat'],
            'badge_label' => $meta['label'],
            'badge_cls' => $meta['badge'],
            'ref' => $ref !== '' ? $ref : ($recId > 0 ? '#' . $recId : '—'),
            'record_id' => $recId,
            'is_issue_link' => $isIssueLink,
            'party_name' => $partyName,
            'party_sub' => $partySub,
            'qty' => $qtyCount,
            'unit_badges' => $unitBadges,
            'comp_badges' => $compBadges,
            'amount_total' => $amtTotal,
            'amount_due' => $amtDue,
            'pay_label' => $payLabel,
            'summary' => implode(' • ', array_slice($summaryParts, 0, 5)),
        ];
        if (count($items) >= $limit) {
            break;
        }
    }
    return $items;
}

/**
 * Resolve human-readable stock origin / path (Supplier, Donor, or Separation Service) for a blood unit.
 */
function bbms_describe_unit_source(array $u): array
{
    $donorName = trim((string)($u['donor_name'] ?? ''));
    $donorCode = trim((string)($u['donor_code'] ?? ''));
    $donorType = trim((string)($u['donor_type'] ?? ''));
    $donType   = trim((string)($u['donation_type'] ?? ''));
    $colLoc    = trim((string)($u['collection_location'] ?? ''));
    $notes     = trim((string)($u['notes'] ?? ''));
    $qrData    = [];
    if (!empty($u['qr_data'])) {
        $decoded = json_decode((string)$u['qr_data'], true);
        if (is_array($decoded)) {
            $qrData = $decoded;
        }
    }

    $isSep = ($donType === 'Separation Only'
        || str_starts_with($notes, 'Separation Only')
        || str_starts_with($donorName, 'Separation Service ('));
    if ($isSep) {
        $hosp = $colLoc;
        if ($hosp === '' && preg_match('/^Separation Service \((.+)\)$/', $donorName, $m)) {
            $hosp = trim($m[1]);
        }
        $name = $hosp !== '' ? $hosp : ($donorName !== '' ? $donorName : 'Separation Service');
        return [
            'name' => $name,
            'path' => 'Separation',
            'badge_cls' => 'bg-info-subtle text-dark border border-info-subtle',
            'search' => strtolower($name . ' separation ' . $colLoc . ' ' . $donorName),
        ];
    }

    $isPurchase = ($donType === 'External Purchase'
        || $donorType === 'External Purchase'
        || (($qrData['src'] ?? '') === 'purchase'));
    if ($isPurchase) {
        $supplier = trim((string)($qrData['supplier'] ?? ''));
        if ($supplier === '' || strcasecmp($supplier, 'External Blood Bank Purchase') === 0) {
            if ($colLoc !== '' && strcasecmp($colLoc, 'External Blood Supplier') !== 0) {
                $supplier = $colLoc;
            } elseif ($donorName !== '') {
                $supplier = $donorName;
            } else {
                $supplier = 'External Purchase';
            }
        }
        return [
            'name' => $supplier,
            'path' => 'Bulk Purchase',
            'badge_cls' => 'bg-warning-subtle text-dark border border-warning-subtle',
            'search' => strtolower($supplier . ' bulk purchase supplier ' . $colLoc . ' ' . $donorName),
        ];
    }

    $name = $donorName !== '' ? $donorName : 'Walk-In Donor';
    $path = match ($donType) {
        'Replacement' => 'Replacement Donor',
        'Directed' => 'Directed Donor',
        'Autologous' => 'Autologous Donor',
        default => 'Donor Bleed',
    };
    return [
        'name' => $name,
        'path' => $path . ($donorCode !== '' ? ' (' . $donorCode . ')' : ''),
        'badge_cls' => 'bg-success-subtle text-success border border-success-subtle',
        'search' => strtolower($name . ' ' . $path . ' ' . $donorCode . ' ' . $donType),
    ];
}

/**
 * Prevent non-Admin edits/voids on entries or expenses belonging to a Closed & Locked shift.
 */
function bbms_assert_shift_mutable(?int $shiftId, ?string $entryDt = null): void
{
    if (function_exists('is_admin') && is_admin()) {
        return;
    }
    bbms_daily_report_ensure();
    if ($shiftId !== null && $shiftId > 0) {
        $sh = db_fetch_one("SELECT id, shift_code, status FROM daily_shift_handovers WHERE id = ?", [$shiftId], 'i');
        if ($sh && ($sh['status'] ?? '') === 'Closed') {
            throw new RuntimeException("Shift {$sh['shift_code']} is CLOSED & LOCKED against tampering. Only Administrator can modify closed shift records.");
        }
    }
    if ($entryDt !== null && $entryDt !== '') {
        $dtCheck = strlen($entryDt) === 10 ? ($entryDt . ' 12:00:00') : $entryDt;
        $closedMatch = db_fetch_one(
            "SELECT shift_code FROM daily_shift_handovers
             WHERE status = 'Closed' AND started_at <= ? AND ended_at IS NOT NULL AND ended_at >= ?
             ORDER BY id DESC LIMIT 1",
            [$dtCheck, $dtCheck],
            'ss'
        );
        if ($closedMatch) {
            throw new RuntimeException("This entry belongs to Closed Shift {$closedMatch['shift_code']} (Locked). Only Administrator can edit closed shift records.");
        }
    }
}

/**
 * Record cash/bank handover to Doctor Sahib (Owner Vault / Account) so staff cash clears cleanly.
 */
function bbms_record_owner_cash_handover(
    float $amount,
    string $toRecipient,
    string $paymentMode,
    string $notes,
    int $uid,
    ?int $shiftId = null,
    string $fromStaffName = '',
    ?string $handoverDate = null
): array {
    bbms_daily_report_ensure();
    $amt = round($amount, 2);
    if ($amt <= 0) {
        throw new RuntimeException('Please enter a handover amount greater than 0.');
    }
    $recipient = trim($toRecipient) !== '' ? mb_substr(trim($toRecipient), 0, 120) : 'Doctor Sahib (Owner)';
    $mode = in_array($paymentMode, ['Cash', 'Bank Transfer', 'Online'], true) ? $paymentMode : 'Cash';
    $hDate = ($handoverDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $handoverDate)) ? $handoverDate : date('Y-m-d');
    $seq = (int)db_fetch_val("SELECT COUNT(*) FROM owner_cash_handovers WHERE handover_date = ?", [$hDate]) + 1;
    $code = 'DRH-' . str_replace('-', '', $hDate) . '-' . str_pad((string)$seq, 2, '0', STR_PAD_LEFT);
    $staff = trim($fromStaffName);
    if ($staff === '' && function_exists('current_user') && current_user()) {
        $staff = (string)(current_user()['full_name'] ?? 'Counter Staff');
    }

    $isOwnerAdmin = (function_exists('is_admin') && is_admin());
    $verBy = $isOwnerAdmin ? ($uid ?: null) : null;
    $verName = $isOwnerAdmin ? ($staff ?: 'Doctor Sahib') : null;
    $verAtSql = $isOwnerAdmin ? 'NOW()' : 'NULL';

    $id = db_insert(
        "INSERT INTO owner_cash_handovers (handover_code, handover_date, handover_datetime, shift_id, from_user_id, from_staff_name, to_recipient, amount, payment_mode, notes, status, verified_by, verified_by_name, verified_at, created_by)
         VALUES (?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, 'Deposited', ?, ?, {$verAtSql}, ?)",
        [$code, $hDate, $shiftId ?: null, $uid ?: null, $staff ?: 'Counter Staff', $recipient, $amt, $mode, mb_substr(trim($notes), 0, 250), $verBy, $verName, $uid ?: null]
    );
    audit_log('OWNER_CASH_HANDOVER', 'finance', $id, $code, null, [
        'from' => $staff,
        'to' => $recipient,
        'amount' => $amt,
        'mode' => $mode,
        'verified_immediately' => $isOwnerAdmin,
    ]);
    return db_fetch_one("SELECT * FROM owner_cash_handovers WHERE id = ?", [$id], 'i') ?: ['id' => $id, 'handover_code' => $code, 'amount' => $amt];
}

function bbms_verify_owner_cash_handover(int $id, int $uid, string $verifierName = ''): array
{
    bbms_daily_report_ensure();
    if (!function_exists('is_admin') || !is_admin()) {
        throw new RuntimeException('Only Doctor Sahib / Administrator login can confirm cash receipt.');
    }
    $row = db_fetch_one("SELECT * FROM owner_cash_handovers WHERE id = ? AND status = 'Deposited'", [$id], 'i');
    if (!$row) {
        throw new RuntimeException('Handover record not found.');
    }
    $vName = trim($verifierName);
    if ($vName === '' && function_exists('current_user') && current_user()) {
        $vName = (string)(current_user()['full_name'] ?? 'Doctor Sahib (Admin)');
    }
    db_exec(
        "UPDATE owner_cash_handovers SET verified_by = ?, verified_by_name = ?, verified_at = NOW() WHERE id = ?",
        [$uid, $vName ?: 'Doctor Sahib', $id],
        'isi'
    );
    audit_log('OWNER_CASH_VERIFIED', 'finance', $id, (string)$row['handover_code'], null, [
        'amount' => (float)$row['amount'],
        'from' => $row['from_staff_name'],
        'verified_by' => $vName,
    ]);
    return db_fetch_one("SELECT * FROM owner_cash_handovers WHERE id = ?", [$id], 'i') ?: $row;
}

function bbms_void_owner_cash_handover(int $id, int $uid): void
{
    bbms_daily_report_ensure();
    if (!function_exists('is_admin') || !is_admin()) {
        throw new RuntimeException('Only Administrator can void an Owner Cash Handover entry.');
    }
    $row = db_fetch_one("SELECT * FROM owner_cash_handovers WHERE id = ? AND status = 'Deposited'", [$id], 'i');
    if (!$row) {
        throw new RuntimeException('Owner cash deposit record not found.');
    }
    db_exec("UPDATE owner_cash_handovers SET status = 'Voided' WHERE id = ?", [$id], 'i');
    audit_log('OWNER_CASH_HANDOVER_VOIDED', 'finance', $id, (string)$row['handover_code'], null, ['amount' => (float)$row['amount']]);
}

/**
 * Date-wise & cumulative reconciliation of Staff Shift Handovers vs Deposits to Doctor Sahib (Owner).
 */
function bbms_get_owner_cash_summary(string $dateYmd = ''): array
{
    bbms_daily_report_ensure();
    $d = $dateYmd !== '' ? $dateYmd : date('Y-m-d');
    $shifts = db_fetch_all(
        "SELECT * FROM daily_shift_handovers WHERE shift_date = ? ORDER BY id ASC",
        [$d],
        's'
    );
    $deposits = db_fetch_all(
        "SELECT * FROM owner_cash_handovers WHERE handover_date = ? AND status = 'Deposited' ORDER BY id DESC",
        [$d],
        's'
    );
    $recentAllDeposits = db_fetch_all(
        "SELECT * FROM owner_cash_handovers WHERE status = 'Deposited' ORDER BY id DESC LIMIT 20"
    );
    $closedShiftCash = 0.0;
    foreach ($shifts as $sh) {
        if (($sh['status'] ?? '') === 'Closed') {
            $closedShiftCash += (float)$sh['closing_cash'];
        }
    }
    $depositedCashDay = 0.0;
    $depositedBankDay = 0.0;
    foreach ($deposits as $dp) {
        if (($dp['payment_mode'] ?? 'Cash') === 'Cash') {
            $depositedCashDay += (float)$dp['amount'];
        } else {
            $depositedBankDay += (float)$dp['amount'];
        }
    }
    $allTimeOwnerCash = (float)db_fetch_val("SELECT COALESCE(SUM(amount), 0) FROM owner_cash_handovers WHERE status = 'Deposited' AND payment_mode = 'Cash'");
    $allTimeOwnerVerified = (float)db_fetch_val("SELECT COALESCE(SUM(amount), 0) FROM owner_cash_handovers WHERE status = 'Deposited' AND verified_at IS NOT NULL");
    $allTimeOwnerTotal = (float)db_fetch_val("SELECT COALESCE(SUM(amount), 0) FROM owner_cash_handovers WHERE status = 'Deposited'");

    return [
        'date' => $d,
        'shifts' => $shifts,
        'deposits' => $deposits,
        'recent_deposits' => $recentAllDeposits,
        'closed_shift_cash' => round($closedShiftCash, 2),
        'deposited_cash_day' => round($depositedCashDay, 2),
        'deposited_bank_day' => round($depositedBankDay, 2),
        'deposited_total_day' => round($depositedCashDay + $depositedBankDay, 2),
        'all_time_cash' => round($allTimeOwnerCash, 2),
        'all_time_verified' => round($allTimeOwnerVerified, 2),
        'all_time_total' => round($allTimeOwnerTotal, 2),
    ];
}

/**
 * Fix / switch an existing supplier purchase expense between Cash/Bank (Paid) and Payment Due,
 * or correct vendor_name / amount cleanly with full audit log.
 */
function bbms_update_supplier_expense_payment(
    int $expenseId,
    string $newMethod,
    ?string $newVendorName,
    ?float $newAmount,
    int $uid
): array {
    $exp = db_fetch_one("SELECT * FROM expenses WHERE id = ? AND is_deleted = 0 AND status != 'Voided'", [$expenseId], 'i');
    if (!$exp) {
        throw new RuntimeException('Purchase / Supplier expense record not found.');
    }

    $cleanMethod = trim($newMethod) !== '' ? trim($newMethod) : (string)$exp['payment_method'];
    $isDue = stripos($cleanMethod, 'Due') !== false;
    $vendor = ($newVendorName !== null && trim($newVendorName) !== '')
        ? mb_substr(trim(preg_replace('/\s+/', ' ', $newVendorName)), 0, 150)
        : (string)$exp['vendor_name'];
    $amt = ($newAmount !== null && $newAmount > 0) ? round($newAmount, 2) : round((float)$exp['amount'], 2);

    $desc = (string)$exp['description'];
    $descNoTag = preg_replace('/^\[PAYMENT DUE\]\s*/i', '', $desc);
    $newDesc = $isDue ? ('[PAYMENT DUE] ' . $descNoTag) : $descNoTag;
    $newStatus = $isDue ? 'Pending Approval' : 'Approved';
    $approvedBy = $isDue ? null : $uid;
    $approvedAt = $isDue ? null : date('Y-m-d H:i:s');

    db_exec(
        "UPDATE expenses
         SET payment_method = ?, vendor_name = ?, amount = ?, description = ?, status = ?, approved_by = ?, approved_at = ?
         WHERE id = ?",
        [$cleanMethod, $vendor, $amt, $newDesc, $newStatus, $approvedBy, $approvedAt, $expenseId],
        'ssdssisi'
    );

    audit_log('SUPPLIER_EXPENSE_UPDATED', 'finance', $expenseId, (string)$exp['expense_code'], json_encode([
        'method' => $exp['payment_method'],
        'vendor' => $exp['vendor_name'],
        'amount' => $exp['amount'],
    ]), [
        'method' => $cleanMethod,
        'vendor' => $vendor,
        'amount' => $amt,
    ]);

    return db_fetch_one("SELECT * FROM expenses WHERE id = ?", [$expenseId], 'i') ?: $exp;
}

/**
 * Unified chronological Live Activity History for any Party (Purchases Paid/Due/Pending, Invoices, Payments, Bags, Audit Events).
 */
function bbms_get_party_complete_activity_history(string $partyName, int $hospitalId = 0, string $buyerKey = ''): array
{
    $cleanName = trim(preg_replace('/\s+/', ' ', $partyName));
    if ($cleanName === '') {
        return [];
    }
    $events = [];

    // 1. All Supplier / Party Expenses (Cash, Bank, Due, Settled)
    $expRows = db_fetch_all(
        "SELECT e.*, u.full_name AS actor_name
         FROM expenses e
         LEFT JOIN users u ON u.id = e.created_by
         WHERE e.is_deleted = 0 AND e.status != 'Voided'
           AND LOWER(TRIM(COALESCE(e.vendor_name, ''))) = LOWER(?)
         ORDER BY e.expense_date DESC, e.id DESC
         LIMIT 80",
        [$cleanName],
        's'
    );
    foreach ($expRows as $er) {
        $isDue = stripos((string)$er['payment_method'], 'Due') !== false;
        $events[] = [
            'sort_dt' => ($er['created_at'] ?: ($er['expense_date'] . ' 12:00:00')),
            'type' => $isDue ? 'Purchase / Payable Due' : 'Purchase Paid (' . $er['payment_method'] . ')',
            'badge_cls' => $isDue ? 'bg-warning-subtle text-dark border border-warning-subtle' : 'bg-success-subtle text-success border border-success-subtle',
            'ref' => (string)$er['expense_code'],
            'details' => (string)$er['description'] . ' [' . $er['category'] . ']',
            'amount' => (float)$er['amount'],
            'direction' => $isDue ? 'Payable' : 'Paid Out',
            'staff' => (string)($er['actor_name'] ?: 'Staff'),
            'bill_url' => 'pages/purchase_bill.php?id=' . (int)$er['id'],
        ];
    }

    // 2. All Blood Bag Stock Purchases / Pending Stock from this Supplier
    $bagRows = db_fetch_all(
        "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.inventory_status,
                bu.collection_datetime, bu.created_at, bu.notes, bc.short_code AS comp_code,
                d.full_name AS donor_name, u.full_name AS actor_name
         FROM blood_units bu
         INNER JOIN donors d ON d.id = bu.donor_id
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         LEFT JOIN donations don ON don.id = bu.donation_id
         LEFT JOIN users u ON u.id = don.created_by
         WHERE bu.is_deleted = 0 AND d.donor_type = 'External Purchase'
           AND (LOWER(TRIM(d.full_name)) = LOWER(?) OR LOWER(COALESCE(bu.notes,'')) LIKE LOWER(?))
         ORDER BY bu.id DESC
         LIMIT 60",
        [$cleanName, '%' . $cleanName . '%'],
        'ss'
    );
    foreach ($bagRows as $br) {
        $bg = $br['confirmed_blood_group'] ?: $br['initial_blood_group'];
        $bagDisp = bbms_display_bag_no((string)$br['barcode']) ?: 'No Bag #';
        $isPend = ($br['inventory_status'] === 'Testing Pending');
        $events[] = [
            'sort_dt' => (string)($br['created_at'] ?: $br['collection_datetime']),
            'type' => $isPend ? 'Pending Stock Bag' : 'Purchased Bag (' . $br['inventory_status'] . ')',
            'badge_cls' => $isPend ? 'bg-warning text-dark' : 'bg-primary-subtle text-primary border border-primary-subtle',
            'ref' => $bagDisp,
            'details' => format_blood_group($bg) . ' ' . $br['comp_code'] . ' — ' . (string)($br['notes'] ?: ''),
            'amount' => 0.0,
            'direction' => 'Stock In',
            'staff' => (string)($br['actor_name'] ?: 'Staff'),
        ];
    }

    // 3. Invoices & Payments for Hospital / Buyer Party
    $invConds = [];
    $invParams = [];
    $invTypes = '';
    if ($hospitalId > 0) {
        $invConds[] = "inv.hospital_id = ?";
        $invParams[] = $hospitalId;
        $invTypes .= 'i';
    }
    if ($buyerKey !== '' || $hospitalId === 0) {
        $invConds[] = "LOWER(TRIM(COALESCE(p.full_name, ''))) = LOWER(?)";
        $invParams[] = $cleanName;
        $invTypes .= 's';
    }
    if (!empty($invConds)) {
        $invRows = db_fetch_all(
            "SELECT inv.id, inv.invoice_number, inv.invoice_date, inv.issue_id, inv.total_amount, inv.paid_amount, inv.balance_amount, inv.status, inv.notes,
                    inv.created_at, bi.issue_code, u.full_name AS actor_name
             FROM invoices inv
             LEFT JOIN patients p ON p.id = inv.patient_id
             LEFT JOIN blood_issues bi ON bi.id = inv.issue_id
             LEFT JOIN users u ON u.id = inv.created_by
             WHERE inv.is_deleted = 0 AND inv.status != 'Cancelled' AND (" . implode(' OR ', $invConds) . ")
             ORDER BY inv.id DESC LIMIT 60",
            $invParams,
            $invTypes
        );
        foreach ($invRows as $ir) {
            $bUrl = !empty($ir['issue_id'])
                ? ('pages/issue_bill.php?id=' . (int)$ir['issue_id'])
                : ('pages/issue_bill.php?invoice_id=' . (int)$ir['id']);
            $events[] = [
                'sort_dt' => (string)($ir['created_at'] ?: $ir['invoice_date']),
                'type' => 'Sale / Issue Bill (' . $ir['status'] . ')',
                'badge_cls' => ((float)$ir['balance_amount'] > 0.009) ? 'bg-danger-subtle text-danger border border-danger-subtle' : 'bg-info-subtle text-info-emphasis border border-info-subtle',
                'ref' => (string)($ir['issue_code'] ?: $ir['invoice_number']),
                'details' => trim((string)$ir['notes'] . ' (Paid: ' . format_money($ir['paid_amount']) . ' | Due: ' . format_money($ir['balance_amount']) . ')'),
                'amount' => (float)$ir['total_amount'],
                'direction' => 'Sale / Bill',
                'staff' => (string)($ir['actor_name'] ?: 'Staff'),
                'bill_url' => $bUrl,
            ];
        }

        $payRows = db_fetch_all(
            "SELECT py.receipt_number, py.payment_date, py.payment_method, py.amount, py.notes, py.created_at, inv.id AS invoice_id, inv.issue_id, inv.invoice_number, u.full_name AS actor_name
             FROM payments py
             INNER JOIN invoices inv ON inv.id = py.invoice_id
             LEFT JOIN patients p ON p.id = inv.patient_id
             LEFT JOIN users u ON u.id = py.received_by
             WHERE py.status != 'Voided' AND inv.is_deleted = 0 AND (" . implode(' OR ', $invConds) . ")
             ORDER BY py.id DESC LIMIT 60",
            $invParams,
            $invTypes
        );
        foreach ($payRows as $pr) {
            $bUrl = !empty($pr['issue_id'])
                ? ('pages/issue_bill.php?id=' . (int)$pr['issue_id'])
                : ('pages/issue_bill.php?invoice_id=' . (int)$pr['invoice_id']);
            $events[] = [
                'sort_dt' => (string)($pr['created_at'] ?: $pr['payment_date']),
                'type' => 'Payment Received (' . $pr['payment_method'] . ')',
                'badge_cls' => 'bg-success text-white',
                'ref' => (string)$pr['receipt_number'],
                'details' => 'Against ' . $pr['invoice_number'] . ($pr['notes'] ? ' — ' . $pr['notes'] : ''),
                'amount' => (float)$pr['amount'],
                'direction' => 'Cash In',
                'staff' => (string)($pr['actor_name'] ?: 'Staff'),
                'bill_url' => $bUrl,
            ];
        }
    }

    // 4. Recent Audit events mentioning this party (switches, manual entries, returns)
    $audRows = db_fetch_all(
        "SELECT al.action, al.record_ref, al.new_values, al.reason, al.created_at, COALESCE(NULLIF(u.full_name, ''), al.username, 'System') AS actor_name
         FROM audit_logs al
         LEFT JOIN users u ON u.id = al.user_id
         WHERE (LOWER(COALESCE(al.record_ref,'')) LIKE LOWER(?) OR LOWER(COALESCE(al.new_values,'')) LIKE LOWER(?) OR LOWER(COALESCE(al.reason,'')) LIKE LOWER(?))
           AND al.action IN ('SUPPLIER_EXPENSE_UPDATED','DUE_PURCHASE_SETTLED','SUPPLIER_KHATA_SETTLED','MANUAL_PARTY_KHATA_ADDED','KHATA_PAYMENT_COLLECTED','BULK_STOCK_PURCHASE','PENDING_STOCK_APPROVED','PENDING_STOCK_DISCARDED')
         ORDER BY al.id DESC LIMIT 40",
        ['%' . $cleanName . '%', '%' . $cleanName . '%', '%' . $cleanName . '%'],
        'sss'
    );
    foreach ($audRows as $ar) {
        $det = trim((string)($ar['record_ref'] ?: ''));
        if (!empty($ar['reason'])) {
            $det .= ($det !== '' ? ' — ' : '') . $ar['reason'];
        }
        $events[] = [
            'sort_dt' => (string)$ar['created_at'],
            'type' => 'Audit: ' . str_replace('_', ' ', ucwords(strtolower((string)$ar['action']), '_')),
            'badge_cls' => 'bg-light text-dark border',
            'ref' => (string)($ar['record_ref'] ?: 'LOG'),
            'details' => $det !== '' ? $det : (string)$ar['action'],
            'amount' => 0.0,
            'direction' => 'Audit',
            'staff' => (string)$ar['actor_name'],
        ];
    }

    usort($events, fn($a, $b) => strcmp((string)$b['sort_dt'], (string)$a['sort_dt']));
    return array_slice($events, 0, 120);
}

/**
 * ============================================================================
 * STAFF MANUAL WORKING SHEET (100% ISOLATED SANDBOX / NO MAIN ERP WRITES)
 * ============================================================================
 */

function bbms_staff_sheet_ensure(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    db_exec(
        "CREATE TABLE IF NOT EXISTS `staff_manual_sheets` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `sheet_date` DATE NOT NULL,
            `opening_cash` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `opening_stock_json` LONGTEXT DEFAULT NULL,
            `opening_cons_json` LONGTEXT DEFAULT NULL,
            `notes` VARCHAR(255) NOT NULL DEFAULT '',
            `is_locked` TINYINT(1) NOT NULL DEFAULT 0,
            `locked_by` VARCHAR(120) DEFAULT NULL,
            `locked_at` DATETIME DEFAULT NULL,
            `created_by` INT UNSIGNED DEFAULT NULL,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_sms_date` (`sheet_date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    db_exec(
        "CREATE TABLE IF NOT EXISTS `staff_manual_entries` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `sheet_date` DATE NOT NULL,
            `entry_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `slip_no` VARCHAR(40) NOT NULL,
            `entry_type` ENUM('OUT','IN','BLEED','DISC','DUE_REC','SEP','CONS_IN') NOT NULL DEFAULT 'OUT',
            `party_name` VARCHAR(160) NOT NULL,
            `hospital_ref` VARCHAR(160) NOT NULL DEFAULT '',
            `blood_group` VARCHAR(16) NOT NULL DEFAULT '',
            `component` VARCHAR(40) NOT NULL DEFAULT 'WB',
            `bag_no` VARCHAR(120) NOT NULL DEFAULT '',
            `qty` INT NOT NULL DEFAULT 1,
            `consumables_json` TEXT DEFAULT NULL,
            `consumables_text` VARCHAR(255) NOT NULL DEFAULT '',
            `payment_status` ENUM('Paid','Online','Due','Partial') NOT NULL DEFAULT 'Paid',
            `billed_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `received_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `due_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `cash_out_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `notes` VARCHAR(255) NOT NULL DEFAULT '',
            `created_by` INT UNSIGNED DEFAULT NULL,
            `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_sme_date` (`sheet_date`, `is_deleted`),
            KEY `idx_sme_type` (`entry_type`, `is_deleted`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $etCol = db_fetch_one("SHOW COLUMNS FROM `staff_manual_entries` LIKE 'entry_type'");
    if ($etCol && stripos((string)($etCol['Type'] ?? ''), 'BLEED') === false) {
        db_exec("ALTER TABLE `staff_manual_entries` MODIFY COLUMN `entry_type` ENUM('OUT','IN','BLEED','DISC','DUE_REC','SEP','CONS_IN') NOT NULL DEFAULT 'OUT'");
    }

    $smsCols = array_column(db_fetch_all("SHOW COLUMNS FROM `staff_manual_sheets`"), 'Field');
    if (!in_array('received_by_name', $smsCols, true)) {
        db_exec("ALTER TABLE `staff_manual_sheets` ADD COLUMN `received_by_name` VARCHAR(120) DEFAULT NULL AFTER `locked_at`");
    }
    if (!in_array('received_amount', $smsCols, true)) {
        db_exec("ALTER TABLE `staff_manual_sheets` ADD COLUMN `received_amount` DECIMAL(12,2) DEFAULT NULL AFTER `received_by_name`");
    }

    db_exec(
        "CREATE TABLE IF NOT EXISTS `staff_manual_expenses` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `expense_date` DATE NOT NULL,
            `expense_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `description` VARCHAR(220) NOT NULL,
            `amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `payment_status` ENUM('Paid','Online','Due','Settled') NOT NULL DEFAULT 'Paid',
            `created_by` INT UNSIGNED DEFAULT NULL,
            `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_smx_date` (`expense_date`, `is_deleted`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/**
 * Read-only capture of live consumable items for Staff Sheet Opening snapshot.
 */
function bbms_staff_capture_live_consumables_open(): array
{
    $items = bbms_get_consumables();
    $out = [];
    foreach ($items as $ci) {
        $out[] = [
            'id' => (int)$ci['id'],
            'item_name' => (string)$ci['item_name'],
            'unit_label' => (string)($ci['unit_label'] ?? 'Pcs'),
            'open' => (int)($ci['quantity'] ?? 0),
        ];
    }
    return $out;
}

/**
 * Get or initialize a Staff Manual Sheet for a date (strictly read-only from main DB).
 */
function bbms_staff_get_or_init_sheet(string $dateYmd, ?int $uid = null, bool $forceSyncLive = false): array
{
    bbms_staff_sheet_ensure();
    $row = db_fetch_one("SELECT * FROM staff_manual_sheets WHERE sheet_date = ? LIMIT 1", [$dateYmd], 's');
    if ($row && !$forceSyncLive) {
        return $row;
    }

    $liveStock = bbms_get_current_stock_snapshot();
    $openStock = [
        'groups' => [],
        'ffp' => (int)($liveStock['ffp'] ?? 0),
        'total_ready' => 0,
    ];
    $tot = 0;
    foreach (get_blood_groups() as $bg) {
        $cnt = (int)($liveStock['groups'][$bg] ?? 0);
        $openStock['groups'][$bg] = $cnt;
        $tot += $cnt;
    }
    $openStock['total_ready'] = $tot + $openStock['ffp'];
    $openCons = bbms_staff_capture_live_consumables_open();

    $stockJson = json_encode($openStock, JSON_UNESCAPED_UNICODE);
    $consJson = json_encode($openCons, JSON_UNESCAPED_UNICODE);

    if ($row) {
        db_exec(
            "UPDATE staff_manual_sheets SET opening_stock_json = ?, opening_cons_json = ? WHERE id = ?",
            [$stockJson, $consJson, (int)$row['id']],
            'ssi'
        );
    } else {
        db_exec(
            "INSERT INTO staff_manual_sheets (sheet_date, opening_cash, opening_stock_json, opening_cons_json, created_by)
             VALUES (?, 0.00, ?, ?, ?)",
            [$dateYmd, $stockJson, $consJson, $uid]
        );
    }

    return db_fetch_one("SELECT * FROM staff_manual_sheets WHERE sheet_date = ? LIMIT 1", [$dateYmd], 's') ?: [];
}

/**
 * Compute full Staff Manual Sheet summary, Stock Chart, Consumable Chart, and Finance Reconciliation.
 */
function bbms_staff_get_summary(string $dateYmd, ?int $uid = null): array
{
    $sheet = bbms_staff_get_or_init_sheet($dateYmd, $uid, false);

    $openRaw = json_decode((string)($sheet['opening_stock_json'] ?? ''), true) ?: [];
    $openSnap = ['groups' => [], 'ffp' => (int)($openRaw['ffp'] ?? 0), 'total_ready' => 0];
    $gm = [];
    foreach (get_blood_groups() as $bg) {
        $openSnap['groups'][$bg] = (int)($openRaw['groups'][$bg] ?? 0);
        $openSnap['total_ready'] += $openSnap['groups'][$bg];
        $gm[$bg] = ['in' => 0, 'out' => 0, 'discard' => 0];
    }
    $openSnap['total_ready'] += $openSnap['ffp'];
    $gm['FFP'] = ['in' => 0, 'out' => 0, 'discard' => 0];

    $openConsArr = json_decode((string)($sheet['opening_cons_json'] ?? ''), true) ?: [];
    $consChart = [];
    foreach ($openConsArr as $oc) {
        $cid = (int)($oc['id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $consChart[$cid] = [
            'id' => $cid,
            'item_name' => (string)($oc['item_name'] ?? ('Item #' . $cid)),
            'unit_label' => (string)($oc['unit_label'] ?? 'Pcs'),
            'open' => (int)($oc['open'] ?? 0),
            'in' => 0,
            'used' => 0,
            'close' => (int)($oc['open'] ?? 0),
        ];
    }

    $entries = db_fetch_all(
        "SELECT sme.*, COALESCE(NULLIF(u.full_name, ''), u.username, 'Staff') AS staff_name
         FROM staff_manual_entries sme
         LEFT JOIN users u ON u.id = sme.created_by
         WHERE sme.is_deleted = 0 AND sme.sheet_date = ?
         ORDER BY sme.id ASC",
        [$dateYmd],
        's'
    );

    $expenses = db_fetch_all(
        "SELECT smx.*, COALESCE(NULLIF(u.full_name, ''), u.username, 'Staff') AS staff_name
         FROM staff_manual_expenses smx
         LEFT JOIN users u ON u.id = smx.created_by
         WHERE smx.is_deleted = 0 AND smx.expense_date = ?
         ORDER BY smx.id ASC",
        [$dateYmd],
        's'
    );

    $totals = [
        'opening_cash' => round((float)($sheet['opening_cash'] ?? 0), 2),
        'entry_count' => count($entries),
        'bags_in' => 0,
        'bags_out' => 0,
        'bags_discarded' => 0,
        'ffp_sep' => 0,
        'sales_billed' => 0.0,
        'sale_cash_in' => 0.0,
        'sale_online_in' => 0.0,
        'due_received' => 0.0,
        'due_received_cash' => 0.0,
        'due_received_online' => 0.0,
        'cash_in' => 0.0,
        'online_in' => 0.0,
        'receivable_due' => 0.0,
        'entry_cash_out' => 0.0,
        'expense_paid' => 0.0,
        'expense_online' => 0.0,
        'expense_due' => 0.0,
        'expense_total' => 0.0,
        'total_cash_out' => 0.0,
        'final_cash' => 0.0,
        'net_online' => 0.0,
    ];

    foreach ($entries as $e) {
        $etype = (string)($e['entry_type'] ?? 'OUT');
        $qty = max(0, (int)($e['qty'] ?? 0));
        $bg = trim((string)($e['blood_group'] ?? ''));
        $comp = trim((string)($e['component'] ?? 'WB'));
        $bucket = ($comp === 'FFP' || strtoupper($bg) === 'FFP') ? 'FFP' : $bg;

        if ($etype === 'OUT' && isset($gm[$bucket])) {
            $gm[$bucket]['out'] += $qty;
            $totals['bags_out'] += $qty;
        } elseif ($etype === 'IN' && isset($gm[$bucket])) {
            $gm[$bucket]['in'] += $qty;
            $totals['bags_in'] += $qty;
        } elseif ($etype === 'DISC' && isset($gm[$bucket])) {
            $gm[$bucket]['discard'] += $qty;
            $totals['bags_discarded'] += $qty;
        }
        // BLEED, SEP, DUE_REC, and CONS_IN do not add or subtract ready blood stock.

        $cMap = json_decode((string)($e['consumables_json'] ?? ''), true);
        if (is_array($cMap)) {
            foreach ($cMap as $cidRaw => $cQtyRaw) {
                $cid = (int)$cidRaw;
                $cq = max(0, (int)$cQtyRaw);
                if ($cid <= 0 || $cq <= 0) {
                    continue;
                }
                if (!isset($consChart[$cid])) {
                    $cItemRow = db_fetch_one("SELECT item_name, unit_label FROM consumable_items WHERE id = ? LIMIT 1", [$cid], 'i');
                    $consChart[$cid] = [
                        'id' => $cid,
                        'item_name' => (string)($cItemRow['item_name'] ?? ('Item #' . $cid)),
                        'unit_label' => (string)($cItemRow['unit_label'] ?? 'Pcs'),
                        'open' => 0,
                        'in' => 0,
                        'used' => 0,
                        'close' => 0,
                    ];
                }
                if ($etype === 'CONS_IN') {
                    $consChart[$cid]['in'] += $cq;
                } else {
                    $consChart[$cid]['used'] += $cq;
                }
            }
        }

        $billed = (float)($e['billed_amount'] ?? 0);
        $rec = (float)($e['received_amount'] ?? 0);
        $due = (float)($e['due_amount'] ?? 0);
        $cOut = (float)($e['cash_out_amount'] ?? 0);
        $payStat = (string)($e['payment_status'] ?? 'Paid');

        if ($etype === 'DUE_REC') {
            $totals['due_received'] += $rec;
            if ($payStat === 'Online') {
                $totals['due_received_online'] += $rec;
            } else {
                $totals['due_received_cash'] += $rec;
            }
        } else {
            $totals['sales_billed'] += $billed;
            if ($payStat === 'Online') {
                $totals['sale_online_in'] += $rec;
            } else {
                $totals['sale_cash_in'] += $rec;
            }
        }
        $totals['receivable_due'] += $due;
        $totals['entry_cash_out'] += $cOut;
    }

    $closeSnap = ['groups' => [], 'ffp' => 0, 'total_ready' => 0];
    foreach (get_blood_groups() as $bg) {
        $val = (int)$openSnap['groups'][$bg] + (int)$gm[$bg]['in'] - (int)$gm[$bg]['out'] - (int)$gm[$bg]['discard'];
        $closeSnap['groups'][$bg] = $val;
        $closeSnap['total_ready'] += $val;
    }
    $closeFfp = (int)$openSnap['ffp'] + (int)$gm['FFP']['in'] - (int)$gm['FFP']['out'] - (int)$gm['FFP']['discard'];
    $closeSnap['ffp'] = $closeFfp;
    $closeSnap['total_ready'] += $closeFfp;

    foreach ($consChart as &$cm) {
        $cm['close'] = (int)$cm['open'] + (int)$cm['in'] - (int)$cm['used'];
    }
    unset($cm);

    foreach ($expenses as $ex) {
        $exStat = (string)($ex['payment_status'] ?? 'Paid');
        if ($exStat === 'Settled') {
            continue;
        }
        $amt = (float)$ex['amount'];
        $totals['expense_total'] += $amt;
        if ($exStat === 'Due') {
            $totals['expense_due'] += $amt;
        } elseif ($exStat === 'Online') {
            $totals['expense_online'] += $amt;
        } else {
            $totals['expense_paid'] += $amt;
        }
    }

    $totals['cash_in'] = round($totals['sale_cash_in'] + $totals['due_received_cash'], 2);
    $totals['online_in'] = round($totals['sale_online_in'] + $totals['due_received_online'], 2);
    $totals['total_cash_out'] = round($totals['entry_cash_out'] + $totals['expense_paid'], 2);
    $totals['final_cash'] = round($totals['opening_cash'] + $totals['cash_in'] - $totals['total_cash_out'], 2);
    $totals['net_online'] = round($totals['online_in'] - $totals['expense_online'], 2);

    $maxSlip = db_fetch_one(
        "SELECT MAX(CAST(slip_no AS UNSIGNED)) AS max_num
         FROM staff_manual_entries
         WHERE is_deleted = 0 AND sheet_date = ?",
        [$dateYmd],
        's'
    );
    $nextSlip = (string)(((int)($maxSlip['max_num'] ?? 0)) + 1);

    return [
        'sheet' => $sheet,
        'open_snap' => $openSnap,
        'close_snap' => $closeSnap,
        'group_movement' => $gm,
        'cons_chart' => array_values($consChart),
        'entries' => $entries,
        'expenses' => $expenses,
        'totals' => $totals,
        'next_slip_no' => $nextSlip,
    ];
}

function bbms_staff_salary_ensure(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    db_exec("
        CREATE TABLE IF NOT EXISTS `staff_payroll_profiles` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT DEFAULT NULL,
            `staff_name` VARCHAR(120) NOT NULL,
            `role_title` VARCHAR(80) NOT NULL DEFAULT 'Staff',
            `phone` VARCHAR(40) NOT NULL DEFAULT '',
            `monthly_salary` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_user` (`user_id`),
            KEY `idx_active` (`is_active`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    db_exec("
        CREATE TABLE IF NOT EXISTS `staff_salary_payments` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `profile_id` INT NOT NULL,
            `salary_month` CHAR(7) NOT NULL,
            `base_salary` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `bonus_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `deduction_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `paid_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `payment_method` VARCHAR(50) NOT NULL DEFAULT 'Cash',
            `payment_date` DATE NOT NULL,
            `notes` VARCHAR(255) NOT NULL DEFAULT '',
            `created_by` INT DEFAULT NULL,
            `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_month` (`salary_month`),
            KEY `idx_profile_month` (`profile_id`, `salary_month`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Seed active system users automatically once if profiles table is empty
    $cnt = (int)db_fetch_val("SELECT COUNT(*) FROM staff_payroll_profiles");
    if ($cnt === 0) {
        $activeUsers = db_fetch_all(
            "SELECT u.id, u.full_name, u.phone, COALESCE(r.role_name, 'Staff') AS role_name
             FROM users u
             LEFT JOIN roles r ON r.id = u.role_id
             WHERE u.is_deleted = 0 AND u.status = 'active'
             ORDER BY u.id ASC"
        );
        foreach ($activeUsers as $au) {
            db_insert(
                "INSERT INTO staff_payroll_profiles (user_id, staff_name, role_title, phone, monthly_salary, is_active)
                 VALUES (?, ?, ?, ?, 0.00, 1)",
                [(int)$au['id'], (string)$au['full_name'], (string)$au['role_name'], (string)($au['phone'] ?? '')]
            );
        }
    }
}

function bbms_get_monthly_salary_summary(string $monthYm): array
{
    bbms_staff_salary_ensure();
    if (!preg_match('/^\d{4}-\d{2}$/', $monthYm)) {
        $monthYm = date('Y-m');
    }
    $profiles = db_fetch_all(
        "SELECT * FROM staff_payroll_profiles ORDER BY is_active DESC, staff_name ASC, id ASC"
    );
    $payments = db_fetch_all(
        "SELECT p.*, COALESCE(u.full_name, 'Staff') AS recorded_by
         FROM staff_salary_payments p
         LEFT JOIN users u ON u.id = p.created_by
         WHERE p.is_deleted = 0 AND p.salary_month = ?
         ORDER BY p.payment_date DESC, p.id DESC",
        [$monthYm],
        's'
    );
    $payByProfile = [];
    foreach ($payments as $pm) {
        $pid = (int)$pm['profile_id'];
        $payByProfile[$pid][] = $pm;
    }

    $rows = [];
    $totPayroll = 0.0;
    $totPaid = 0.0;
    $totRemaining = 0.0;
    $paidCount = 0;
    $pendingCount = 0;

    foreach ($profiles as $pr) {
        $pid = (int)$pr['id'];
        $pList = $payByProfile[$pid] ?? [];
        if ((int)$pr['is_active'] === 0 && empty($pList)) {
            continue;
        }
        $base = round((float)$pr['monthly_salary'], 2);
        $paid = 0.0;
        $bonus = 0.0;
        $deduct = 0.0;
        foreach ($pList as $pm) {
            $paid += (float)$pm['paid_amount'];
            $bonus += (float)$pm['bonus_amount'];
            $deduct += (float)$pm['deduction_amount'];
        }
        $netPayable = max(0.0, round($base + $bonus - $deduct, 2));
        $remaining = max(0.0, round($netPayable - $paid, 2));

        if ($netPayable <= 0.009 && $paid <= 0.009) {
            $status = 'Not Set';
        } elseif ($remaining <= 0.009) {
            $status = 'Paid';
            $paidCount++;
        } elseif ($paid > 0.009) {
            $status = 'Partial';
            $pendingCount++;
        } else {
            $status = 'Pending';
            $pendingCount++;
        }

        $totPayroll += $netPayable;
        $totPaid += $paid;
        $totRemaining += $remaining;

        $rows[] = [
            'profile' => $pr,
            'payments' => $pList,
            'base_salary' => $base,
            'bonus' => round($bonus, 2),
            'deduction' => round($deduct, 2),
            'net_payable' => $netPayable,
            'paid' => round($paid, 2),
            'remaining' => $remaining,
            'status' => $status,
        ];
    }

    return [
        'month' => $monthYm,
        'rows' => $rows,
        'totals' => [
            'staff_count' => count($rows),
            'payroll_total' => round($totPayroll, 2),
            'paid_total' => round($totPaid, 2),
            'remaining_total' => round($totRemaining, 2),
            'paid_count' => $paidCount,
            'pending_count' => $pendingCount,
        ],
    ];
}






