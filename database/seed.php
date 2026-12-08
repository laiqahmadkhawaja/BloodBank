<?php
/**
 * Database Installer & Seeder (CLI or include-safe)
 * Applies database/schema.sql and seeds roles, permissions, users, dynamic settings,
 * document sequences, blood components, storage locations, and lookup items.
 */

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$dbHost = getenv('BBMS_DB_HOST') ?: '127.0.0.1';
$dbUser = getenv('BBMS_DB_USER') ?: 'root';
$dbPass = getenv('BBMS_DB_PASS') ?: '';
$dbName = getenv('BBMS_DB_NAME') ?: 'blood_bank_db';
$dbPort = (int)(getenv('BBMS_DB_PORT') ?: 3306);

$conn = new mysqli($dbHost, $dbUser, $dbPass, '', $dbPort);
$conn->set_charset('utf8mb4');

$schemaSql = file_get_contents(__DIR__ . '/schema.sql');
if ($dbName !== 'blood_bank_db') {
    $schemaSql = str_replace('`blood_bank_db`', '`' . str_replace('`', '', $dbName) . '`', $schemaSql);
}
$conn->multi_query($schemaSql);
while ($conn->more_results()) {
    $conn->next_result();
}
$conn->select_db($dbName);

// ---------------------------------------------------------------------------
// 1. Roles (8 standard roles from PRD)
// ---------------------------------------------------------------------------
$roles = [
    ['super_admin', 'Super Admin', 'Full system configuration, users, roles, access and audit', 1],
    ['blood_bank_manager', 'Blood Bank Manager', 'Inventory, donations, requests, reports, operations', 1],
    ['medical_officer', 'Medical Officer', 'Donor suitability, screening, clinical approvals', 1],
    ['lab_technician', 'Lab Technician', 'Testing, blood grouping, cross-matching, processing', 1],
    ['inventory_officer', 'Inventory Officer', 'Storage, stock movements, expiry, dispatch', 1],
    ['receptionist', 'Receptionist', 'Donor registration, patients, hospital requests', 1],
    ['accounts_officer', 'Accounts Officer', 'Invoices, receipts, expenses, accounts and billing', 1],
    ['auditor', 'Auditor', 'Read-only reports, audit logs, stock verification', 1],
];

$stmtRole = $conn->prepare("INSERT INTO roles (role_key, role_name, description, is_system) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE role_name=VALUES(role_name), description=VALUES(description)");
foreach ($roles as $r) {
    $stmtRole->bind_param('sssi', $r[0], $r[1], $r[2], $r[3]);
    $stmtRole->execute();
}
$stmtRole->close();

// ---------------------------------------------------------------------------
// 2. Permissions Matrix (Module + Action)
// ---------------------------------------------------------------------------
$modules = [
    'dashboard'        => ['view', 'export'],
    'donors'           => ['view', 'create', 'edit', 'delete', 'export', 'print', 'view_restricted'],
    'donor_screening'  => ['view', 'create', 'edit', 'approve', 'reject'],
    'donations'        => ['view', 'create', 'edit', 'approve', 'reject', 'delete', 'print'],
    'laboratory'       => ['view', 'create', 'edit', 'approve', 'reject', 'view_restricted'],
    'components'       => ['view', 'create', 'edit', 'approve', 'reject', 'print'],
    'inventory'        => ['view', 'create', 'edit', 'approve', 'adjust_stock', 'export', 'print'],
    'cold_chain'       => ['view', 'create', 'edit', 'approve'],
    'patients'         => ['view', 'create', 'edit', 'delete', 'view_restricted'],
    'hospitals'        => ['view', 'create', 'edit', 'delete', 'export'],
    'requests'         => ['view', 'create', 'edit', 'approve', 'reject', 'delete', 'print'],
    'crossmatch'       => ['view', 'create', 'edit', 'approve', 'reject', 'print'],
    'reservations'     => ['view', 'create', 'edit', 'reject'],
    'issues'           => ['view', 'create', 'issue', 'approve', 'print', 'export'],
    'returns'          => ['view', 'create', 'receive', 'approve', 'reject'],
    'discards'         => ['view', 'create', 'approve', 'reject', 'print'],
    'emergency_finder' => ['view', 'create', 'export'],
    'certificates'     => ['view', 'create', 'print', 'export'],
    'finance'          => ['view', 'create', 'edit', 'approve', 'reject', 'delete', 'print', 'export'],
    'notifications'    => ['view', 'create'],
    'reports'          => ['view', 'print', 'export'],
    'quality'          => ['view', 'create', 'edit', 'approve'],
    'audit'            => ['view', 'export'],
    'users'            => ['view', 'create', 'edit', 'delete'],
    'roles'            => ['view', 'create', 'edit'],
    'settings'         => ['view', 'edit'],
    'backup'           => ['view', 'create', 'approve', 'export'],
];

$stmtPerm = $conn->prepare("INSERT INTO permissions (module_key, page_key, action_key, permission_key, description) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE description=VALUES(description)");
foreach ($modules as $mod => $actions) {
    foreach ($actions as $act) {
        $permKey = $mod . '.' . $act;
        $desc = ucwords(str_replace('_', ' ', $mod)) . ' - ' . ucwords(str_replace('_', ' ', $act));
        $stmtPerm->bind_param('sssss', $mod, $mod, $act, $permKey, $desc);
        $stmtPerm->execute();
    }
}
$stmtPerm->close();

// Fetch role IDs and permission IDs
$roleIds = [];
$res = $conn->query("SELECT id, role_key FROM roles");
while ($row = $res->fetch_assoc()) {
    $roleIds[$row['role_key']] = (int)$row['id'];
}
$permIds = [];
$res = $conn->query("SELECT id, permission_key FROM permissions");
while ($row = $res->fetch_assoc()) {
    $permIds[$row['permission_key']] = (int)$row['id'];
}

$rolePermMap = [
    'super_admin' => array_keys($permIds),
    'blood_bank_manager' => [
        'dashboard.view','dashboard.export',
        'donors.view','donors.create','donors.edit','donors.delete','donors.export','donors.print','donors.view_restricted',
        'donor_screening.view','donor_screening.approve','donor_screening.reject',
        'donations.view','donations.create','donations.edit','donations.approve','donations.reject','donations.print',
        'laboratory.view','laboratory.approve','laboratory.reject','laboratory.view_restricted',
        'components.view','components.create','components.approve','components.reject','components.print',
        'inventory.view','inventory.create','inventory.edit','inventory.approve','inventory.adjust_stock','inventory.export','inventory.print',
        'cold_chain.view','cold_chain.create','cold_chain.edit','cold_chain.approve',
        'patients.view','patients.create','patients.edit','patients.view_restricted',
        'hospitals.view','hospitals.create','hospitals.edit','hospitals.export',
        'requests.view','requests.create','requests.edit','requests.approve','requests.reject','requests.print',
        'crossmatch.view','crossmatch.approve','crossmatch.reject','crossmatch.print',
        'reservations.view','reservations.create','reservations.edit','reservations.reject',
        'issues.view','issues.create','issues.issue','issues.approve','issues.print','issues.export',
        'returns.view','returns.create','returns.receive','returns.approve','returns.reject',
        'discards.view','discards.create','discards.approve','discards.reject','discards.print',
        'emergency_finder.view','emergency_finder.create','emergency_finder.export',
        'certificates.view','certificates.create','certificates.print','certificates.export',
        'finance.view','finance.approve','finance.print','finance.export',
        'notifications.view','notifications.create',
        'reports.view','reports.print','reports.export',
        'quality.view','quality.create','quality.edit','quality.approve',
        'audit.view','audit.export',
        'users.view','settings.view'
    ],
    'medical_officer' => [
        'dashboard.view',
        'donors.view','donors.edit','donors.view_restricted',
        'donor_screening.view','donor_screening.create','donor_screening.edit','donor_screening.approve','donor_screening.reject',
        'donations.view','donations.approve','donations.reject','donations.print',
        'laboratory.view','laboratory.approve','laboratory.reject','laboratory.view_restricted',
        'components.view','components.approve',
        'inventory.view',
        'cold_chain.view','cold_chain.approve',
        'patients.view','patients.view_restricted',
        'hospitals.view',
        'requests.view','requests.approve','requests.reject',
        'crossmatch.view','crossmatch.approve','crossmatch.reject',
        'returns.view','returns.approve','returns.reject',
        'discards.view','discards.approve','discards.reject',
        'emergency_finder.view','emergency_finder.create',
        'certificates.view','certificates.print',
        'quality.view','quality.create','quality.edit','quality.approve',
        'reports.view'
    ],
    'lab_technician' => [
        'dashboard.view',
        'donors.view',
        'donations.view','donations.create','donations.edit','donations.print',
        'laboratory.view','laboratory.create','laboratory.edit','laboratory.approve','laboratory.view_restricted',
        'components.view','components.create','components.edit','components.print',
        'inventory.view',
        'cold_chain.view','cold_chain.create',
        'patients.view',
        'requests.view',
        'crossmatch.view','crossmatch.create','crossmatch.edit','crossmatch.approve','crossmatch.print',
        'quality.view','quality.create',
        'reports.view'
    ],
    'inventory_officer' => [
        'dashboard.view',
        'donors.view',
        'donations.view',
        'components.view','components.print',
        'inventory.view','inventory.create','inventory.edit','inventory.adjust_stock','inventory.export','inventory.print',
        'cold_chain.view','cold_chain.create','cold_chain.edit',
        'hospitals.view','patients.view',
        'requests.view',
        'crossmatch.view',
        'reservations.view','reservations.create','reservations.edit','reservations.reject',
        'issues.view','issues.create','issues.issue','issues.print','issues.export',
        'returns.view','returns.create','returns.receive',
        'discards.view','discards.create','discards.print',
        'quality.view','quality.create',
        'reports.view','reports.print','reports.export'
    ],
    'receptionist' => [
        'dashboard.view',
        'donors.view','donors.create','donors.edit','donors.print',
        'donor_screening.view','donor_screening.create',
        'donations.view','donations.create','donations.print',
        'patients.view','patients.create','patients.edit',
        'hospitals.view','hospitals.create','hospitals.edit',
        'requests.view','requests.create','requests.edit','requests.print',
        'emergency_finder.view','emergency_finder.create',
        'certificates.view','certificates.create','certificates.print',
        'notifications.view','notifications.create'
    ],
    'accounts_officer' => [
        'dashboard.view',
        'hospitals.view','hospitals.export',
        'patients.view',
        'requests.view',
        'issues.view','issues.print',
        'finance.view','finance.create','finance.edit','finance.approve','finance.reject','finance.print','finance.export',
        'reports.view','reports.print','reports.export'
    ],
    'auditor' => [
        'dashboard.view','dashboard.export',
        'donors.view','donors.export',
        'donor_screening.view',
        'donations.view',
        'laboratory.view',
        'components.view',
        'inventory.view','inventory.export',
        'cold_chain.view',
        'patients.view',
        'hospitals.view',
        'requests.view',
        'crossmatch.view',
        'reservations.view',
        'issues.view','issues.export',
        'returns.view',
        'discards.view',
        'finance.view','finance.export',
        'reports.view','reports.print','reports.export',
        'quality.view',
        'audit.view','audit.export'
    ],
];

$stmtRp = $conn->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id, record_scope) VALUES (?, ?, 'all')");
foreach ($rolePermMap as $rKey => $pKeys) {
    $rid = $roleIds[$rKey];
    foreach ($pKeys as $pKey) {
        if (isset($permIds[$pKey])) {
            $pid = $permIds[$pKey];
            $stmtRp->bind_param('ii', $rid, $pid);
            $stmtRp->execute();
        }
    }
}
$stmtRp->close();

// ---------------------------------------------------------------------------
// 3. Initial Staff Users (default password: Password@123)
// ---------------------------------------------------------------------------
$defaultUsers = [
    ['admin', 'System Administrator', 'admin@bloodbank.pk', '0300-0000001', 'Super Administrator', 'Administration', 'super_admin'],
    ['manager', 'Dr. Tariq Mahmood', 'manager@bloodbank.pk', '0300-0000002', 'Blood Bank Manager', 'Operations', 'blood_bank_manager'],
    ['medical', 'Dr. Ayesha Siddiqui', 'medical@bloodbank.pk', '0300-0000003', 'Senior Medical Officer', 'Clinical', 'medical_officer'],
    ['labtech', 'Bilal Ahmed', 'lab@bloodbank.pk', '0300-0000004', 'Senior Lab Technologist', 'Laboratory', 'lab_technician'],
    ['inventory', 'Salman Raza', 'inventory@bloodbank.pk', '0300-0000005', 'Inventory Officer', 'Cold Chain & Stock', 'inventory_officer'],
    ['reception', 'Sana Khan', 'reception@bloodbank.pk', '0300-0000006', 'Front Desk Coordinator', 'Donor Reception', 'receptionist'],
    ['accounts', 'Kamran Qureshi', 'accounts@bloodbank.pk', '0300-0000007', 'Accounts Officer', 'Finance', 'accounts_officer'],
    ['auditor', 'Nadia Farooq', 'auditor@bloodbank.pk', '0300-0000008', 'Quality & Compliance Auditor', 'Quality Assurance', 'auditor'],
];

$stmtUser = $conn->prepare("INSERT INTO users (username, full_name, email, phone, designation, department, password_hash, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'active') ON DUPLICATE KEY UPDATE full_name=VALUES(full_name)");
$stmtUr = $conn->prepare("INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)");
$defaultPassHash = password_hash('Password@123', PASSWORD_DEFAULT);

foreach ($defaultUsers as $u) {
    $stmtUser->bind_param('sssssss', $u[0], $u[1], $u[2], $u[3], $u[4], $u[5], $defaultPassHash);
    $stmtUser->execute();
    $resUid = $conn->query("SELECT id FROM users WHERE username = '" . $conn->real_escape_string($u[0]) . "'");
    $uid = (int)$resUid->fetch_assoc()['id'];
    $rid = $roleIds[$u[6]];
    $stmtUr->bind_param('ii', $uid, $rid);
    $stmtUr->execute();
}
$stmtUser->close();
$stmtUr->close();

// ---------------------------------------------------------------------------
// 4. Document Sequences
// ---------------------------------------------------------------------------
$yrFull = date('Y');
$yrShort = date('y');
$sequences = [
    ['donor', 'DNR', 'Y', $yrFull, 0, 6],
    ['donation', 'DON', 'Y', $yrFull, 0, 6],
    ['blood_bag', 'BB', 'y', $yrShort, 0, 8],
    ['patient', 'PAT', 'Y', $yrFull, 0, 6],
    ['hospital', 'HSP', 'Y', $yrFull, 0, 4],
    ['request', 'REQ', 'Y', $yrFull, 0, 6],
    ['crossmatch', 'XM', 'Y', $yrFull, 0, 6],
    ['reservation', 'RES', 'Y', $yrFull, 0, 6],
    ['issue', 'ISS', 'Y', $yrFull, 0, 6],
    ['voucher', 'VCH', 'Y', $yrFull, 0, 6],
    ['return', 'RET', 'Y', $yrFull, 0, 6],
    ['discard', 'DSC', 'Y', $yrFull, 0, 6],
    ['reaction', 'RCT', 'Y', $yrFull, 0, 6],
    ['processing', 'PRC', 'Y', $yrFull, 0, 6],
    ['movement', 'MOV', 'Y', $yrFull, 0, 7],
    ['temp_alert', 'ALT', 'Y', $yrFull, 0, 5],
    ['incident', 'INC', 'Y', $yrFull, 0, 5],
    ['capa', 'CAPA', 'Y', $yrFull, 0, 5],
    ['audit', 'AUD', 'Y', $yrFull, 0, 5],
    ['equipment', 'EQP', 'Y', $yrFull, 0, 4],
    ['invoice', 'INV', 'Y', $yrFull, 0, 6],
    ['receipt', 'RCPT', 'Y', $yrFull, 0, 6],
    ['expense', 'EXP', 'Y', $yrFull, 0, 6],
    ['certificate', 'CERT', 'Y', $yrFull, 0, 6],
];

$stmtSeq = $conn->prepare("INSERT IGNORE INTO document_sequences (doc_type, prefix, year_format, current_year, last_seq, pad_length) VALUES (?, ?, ?, ?, ?, ?)");
foreach ($sequences as $s) {
    $stmtSeq->bind_param('ssssii', $s[0], $s[1], $s[2], $s[3], $s[4], $s[5]);
    $stmtSeq->execute();
}
$stmtSeq->close();

// ---------------------------------------------------------------------------
// 5. System Settings (Dynamic configuration - no hardcoded business rules)
// ---------------------------------------------------------------------------
$settings = [
    ['general', 'blood_bank_name', 'Pakistan Regional Blood Center & Transfusion Services', 'string', 'Blood Bank Name', 'Displayed on headers, vouchers, and donor certificates'],
    ['general', 'blood_bank_short_name', 'PRBC Blood Bank', 'string', 'Short Name', 'Compact brand title in sidebar and receipts'],
    ['general', 'blood_bank_address', 'Sector G-8/3, Medical Complex Road, Islamabad, Pakistan', 'string', 'Address', 'Physical address printed on vouchers and certificates'],
    ['general', 'blood_bank_phone', '+92-51-9261234', 'string', 'Contact Phone', 'Primary emergency helpline'],
    ['general', 'blood_bank_email', 'info@bloodbank.pk', 'string', 'Contact Email', 'Official email address'],
    ['general', 'operating_hours', '24/7 Emergency & Routine: 08:00 AM - 08:00 PM', 'string', 'Operating Hours', 'Displayed on donor & hospital portals'],
    ['general', 'license_no', 'PBTA-REG-2026-0412', 'string', 'Regulatory License No.', 'Blood Transfusion Authority registration'],
    ['general', 'timezone', 'Asia/Karachi', 'string', 'Time Zone', 'PHP default timezone'],
    ['general', 'date_format', 'd/m/Y', 'string', 'Date Format', 'PHP date() display format (DD/MM/YYYY)'],
    ['general', 'datetime_format', 'd/m/Y h:i A', 'string', 'Date & Time Format', 'PHP date() display format'],
    ['general', 'currency_symbol', 'PKR', 'string', 'Currency', 'Billing and expense currency'],
    ['general', 'financial_year', '2026-2027', 'string', 'Financial Year', 'Active fiscal year'],
    ['rules', 'donor_min_age', '18', 'int', 'Minimum Donor Age (Years)', 'Policy threshold for donor screening'],
    ['rules', 'donor_max_age', '65', 'int', 'Maximum Donor Age (Years)', 'Policy threshold for donor screening'],
    ['rules', 'donor_min_weight_kg', '50', 'float', 'Minimum Weight (kg)', 'Minimum donor body weight'],
    ['rules', 'donor_min_hb_male', '13.0', 'float', 'Minimum Hemoglobin Male (g/dL)', 'Policy screening threshold'],
    ['rules', 'donor_min_hb_female', '12.5', 'float', 'Minimum Hemoglobin Female (g/dL)', 'Policy screening threshold'],
    ['rules', 'donation_interval_male_days', '90', 'int', 'Whole Blood Interval Male (Days)', 'Minimum days between whole blood donations'],
    ['rules', 'donation_interval_female_days', '120', 'int', 'Whole Blood Interval Female (Days)', 'Minimum days between whole blood donations'],
    ['rules', 'cnic_required', '0', 'bool', 'Require Donor CNIC', 'Whether CNIC is mandatory during donor registration'],
    ['rules', 'expiry_alert_days_primary', '30', 'int', 'Expiry Warning Window (Days)', 'First expiry warning threshold'],
    ['rules', 'expiry_alert_days_urgent', '7', 'int', 'Urgent Expiry Window (Days)', 'Urgent expiry warning threshold'],
    ['rules', 'expiry_alert_days_critical', '3', 'int', 'Critical Expiry Window (Days)', 'Critical expiry warning threshold'],
    ['rules', 'reservation_default_hours', '24', 'int', 'Reservation Validity (Hours)', 'Default reservation expiry duration'],
    ['rules', 'crossmatch_validity_hours', '72', 'int', 'Cross-Match Validity (Hours)', 'Hours before cross-match must be re-evaluated'],
    ['rules', 'require_crossmatch_for_issue', '1', 'bool', 'Require Approved Cross-Match for Red Cell Issue', 'Enforce patient-unit cross-match before issue'],
    ['rules', 'low_stock_default_threshold', '5', 'int', 'Default Low Stock Threshold', 'Fallback threshold when blood group/component threshold not set'],
    ['rules', 'critical_stock_default_threshold', '2', 'int', 'Default Critical Stock Threshold', 'Fallback critical stock alert level'],
    ['finance', 'billing_enabled', '1', 'bool', 'Enable Finance & Billing Module', 'Toggle hospital/patient billing features'],
    ['finance', 'tax_percentage', '0', 'float', 'Default Tax (%)', 'Tax rate on invoices'],
    ['finance', 'service_charge_default', '500', 'float', 'Default Screening & Processing Fee', 'Default service fee item'],
    ['finance', 'crossmatch_fee_default', '800', 'float', 'Default Cross-Match Fee', 'Default cross-match fee item'],
    ['notifications', 'sms_enabled', '0', 'bool', 'Enable Live SMS Gateway', 'When disabled, logs simulated/queued messages safely'],
    ['notifications', 'whatsapp_enabled', '1', 'bool', 'Enable WhatsApp Click-to-Chat', 'Enables wa.me contact links where donor consented'],
    ['notifications', 'sms_provider_url', '', 'string', 'SMS Gateway Endpoint', 'Configurable HTTP SMS provider URL'],
    ['security', 'session_timeout_minutes', '45', 'int', 'Session Idle Timeout (Minutes)', 'Auto-logout after inactivity'],
    ['security', 'max_login_attempts', '5', 'int', 'Max Failed Login Attempts', 'Lockout threshold'],
    ['security', 'lockout_minutes', '15', 'int', 'Lockout Duration (Minutes)', 'Account lockout duration'],
    ['backup', 'backup_directory', 'storage/backups', 'string', 'Backup Storage Directory', 'Protected non-public path relative to app root or absolute'],
    ['print', 'voucher_handling_note', 'Maintain cold chain (2-6 C for RBC/WB; -18 C or below for FFP; 20-24 C agitated for Platelets). Inspect bag before transfusion. Do not warm unless indicated.', 'text', 'Issue Voucher Handling Note', 'Printed on every Blood Issue Voucher'],
];

$stmtSet = $conn->prepare("INSERT INTO system_settings (setting_group, setting_key, setting_value, value_type, label, description) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE label=VALUES(label), description=VALUES(description)");
foreach ($settings as $st) {
    $stmtSet->bind_param('ssssss', $st[0], $st[1], $st[2], $st[3], $st[4], $st[5]);
    $stmtSet->execute();
}
$stmtSet->close();

// ---------------------------------------------------------------------------
// 6. Blood Components (Configurable Master)
// ---------------------------------------------------------------------------
$components = [
    ['WB',   'Whole Blood',                 'WB',  35,  2.0,  6.0,  'Blood Refrigerator', 1, 2500.00, 5, 2],
    ['PRBC', 'Packed Red Blood Cells',      'RBC', 42,  2.0,  6.0,  'Blood Refrigerator', 0, 2200.00, 6, 3],
    ['FFP',  'Fresh Frozen Plasma',         'FFP', 365, -30.0, -18.0, 'Plasma Freezer',  0, 1500.00, 5, 2],
    ['PLS',  'Plasma',                      'PLS', 365, -30.0, -18.0, 'Plasma Freezer',  0, 1200.00, 4, 2],
    ['PLT',  'Platelet Concentrate',        'PLT', 5,   20.0, 24.0, 'Platelet Incubator', 0, 3000.00, 4, 2],
    ['CRYO', 'Cryoprecipitate',             'CRY', 365, -30.0, -18.0, 'Plasma Freezer',  0, 1800.00, 3, 1],
];

$stmtComp = $conn->prepare("INSERT INTO blood_components (code, name, short_code, default_shelf_life_days, storage_temp_min, storage_temp_max, default_storage_type, is_separable, default_price, low_stock_threshold, critical_stock_threshold) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name=VALUES(name)");
foreach ($components as $c) {
    $stmtComp->bind_param('sssidssidii', $c[0], $c[1], $c[2], $c[3], $c[4], $c[5], $c[6], $c[7], $c[8], $c[9], $c[10]);
    $stmtComp->execute();
}
$stmtComp->close();

// ---------------------------------------------------------------------------
// 7. Storage Locations & Cold Chain Equipment
// ---------------------------------------------------------------------------
$locations = [
    ['REF-01', 'Main Blood Refrigerator #1', 'Blood Refrigerator', 2.0, 6.0, 250, 'Primary available RBC/WB inventory'],
    ['REF-02', 'Quarantine Blood Refrigerator', 'Quarantine Storage', 2.0, 6.0, 120, 'Unapproved / testing pending / returned units'],
    ['FRZ-01', 'Deep Plasma Freezer #1 (-30C)', 'Plasma Freezer', -35.0, -18.0, 300, 'FFP, Plasma, and Cryoprecipitate storage'],
    ['PLT-01', 'Platelet Agitator Incubator #1', 'Platelet Incubator', 20.0, 24.0, 80, 'Continuous agitation 22C storage'],
    ['EMG-01', 'Emergency Dispatch Refrigerator', 'Emergency Stock Location', 2.0, 6.0, 40, 'O- and ready-to-issue emergency stock'],
];

$stmtLoc = $conn->prepare("INSERT INTO storage_locations (location_code, location_name, storage_type, temp_min, temp_max, capacity, notes) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE location_name=VALUES(location_name)");
foreach ($locations as $loc) {
    $stmtLoc->bind_param('sssddis', $loc[0], $loc[1], $loc[2], $loc[3], $loc[4], $loc[5], $loc[6]);
    $stmtLoc->execute();
}
$stmtLoc->close();

// Seed equipment linked to storage locations
$locMap = [];
$resLoc = $conn->query("SELECT id, location_code FROM storage_locations");
while ($row = $resLoc->fetch_assoc()) {
    $locMap[$row['location_code']] = (int)$row['id'];
}
$equipments = [
    ['EQP-2026-0001', 'Helmer Blood Bank Refrigerator iB125', 'Blood Refrigerator', 'HLM-90123', 'Helmer Scientific', $locMap['REF-01'] ?? null],
    ['EQP-2026-0002', 'Haier Quarantine Refrigerator HXC-158', 'Blood Refrigerator', 'HR-44521', 'Haier Biomedical', $locMap['REF-02'] ?? null],
    ['EQP-2026-0003', 'Thermo Ultra-Low Plasma Freezer', 'Plasma Freezer', 'THM-77812', 'Thermo Fisher', $locMap['FRZ-01'] ?? null],
    ['EQP-2026-0004', 'Helmer Platelet Incubator PC1200h', 'Platelet Incubator', 'PLT-33410', 'Helmer Scientific', $locMap['PLT-01'] ?? null],
    ['EQP-2026-0005', 'Refrigerated Blood Bank Centrifuge', 'Centrifuge', 'CEN-88210', 'Eppendorf', null],
];
$stmtEq = $conn->prepare("INSERT INTO equipment (equipment_code, name, equipment_type, serial_number, manufacturer, storage_location_id, last_calibration_date, next_calibration_date, status) VALUES (?, ?, ?, ?, ?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 180 DAY), 'Operational') ON DUPLICATE KEY UPDATE name=VALUES(name)");
foreach ($equipments as $eq) {
    $stmtEq->bind_param('sssssi', $eq[0], $eq[1], $eq[2], $eq[3], $eq[4], $eq[5]);
    $stmtEq->execute();
}
$stmtEq->close();

// ---------------------------------------------------------------------------
// 8. Dynamic Lookup Items (Blood Groups, Donation Types, Screening Tests, Deferral Reasons, etc.)
// ---------------------------------------------------------------------------
$lookups = [
    // Blood groups + low stock thresholds + configurable compatibility reference
    ['blood_group', 'A+',  'A+',  json_encode(['abo'=>'A','rh'=>'Positive','low_threshold'=>5,'critical_threshold'=>2,'compatible_donor_groups'=>['A+','A-','O+','O-']]), 1],
    ['blood_group', 'B+',  'B+',  json_encode(['abo'=>'B','rh'=>'Positive','low_threshold'=>6,'critical_threshold'=>2,'compatible_donor_groups'=>['B+','B-','O+','O-']]), 2],
    ['blood_group', 'O+',  'O+',  json_encode(['abo'=>'O','rh'=>'Positive','low_threshold'=>8,'critical_threshold'=>3,'compatible_donor_groups'=>['O+','O-']]), 3],
    ['blood_group', 'AB+', 'AB+', json_encode(['abo'=>'AB','rh'=>'Positive','low_threshold'=>3,'critical_threshold'=>1,'compatible_donor_groups'=>['A+','A-','B+','B-','AB+','AB-','O+','O-']]), 4],
    ['blood_group', 'A-',  'A-',  json_encode(['abo'=>'A','rh'=>'Negative','low_threshold'=>3,'critical_threshold'=>1,'compatible_donor_groups'=>['A-','O-']]), 5],
    ['blood_group', 'B-',  'B-',  json_encode(['abo'=>'B','rh'=>'Negative','low_threshold'=>3,'critical_threshold'=>1,'compatible_donor_groups'=>['B-','O-']]), 6],
    ['blood_group', 'O-',  'O-',  json_encode(['abo'=>'O','rh'=>'Negative','low_threshold'=>4,'critical_threshold'=>2,'compatible_donor_groups'=>['O-']]), 7],
    ['blood_group', 'AB-', 'AB-', json_encode(['abo'=>'AB','rh'=>'Negative','low_threshold'=>2,'critical_threshold'=>1,'compatible_donor_groups'=>['A-','B-','AB-','O-']]), 8],

    // Donation Types
    ['donation_type', 'WHOLE_BLOOD', 'Whole Blood', json_encode(['default_volume_ml'=>450,'interval_days'=>90]), 1],
    ['donation_type', 'APHERESIS',   'Apheresis',   json_encode(['default_volume_ml'=>300,'interval_days'=>14]), 2],
    ['donation_type', 'PLATELET',    'Platelet Donation', json_encode(['default_volume_ml'=>250,'interval_days'=>14]), 3],
    ['donation_type', 'PLASMA',      'Plasma Donation', json_encode(['default_volume_ml'=>600,'interval_days'=>14]), 4],

    // Mandatory TTI Screening Tests
    ['screening_test', 'HIV',     'HIV I & II (Anti-HIV)',      json_encode(['mandatory'=>true,'default_method'=>'ELISA / Chemiluminescence']), 1],
    ['screening_test', 'HBSAG',   'Hepatitis B (HBsAg)',        json_encode(['mandatory'=>true,'default_method'=>'ELISA / Chemiluminescence']), 2],
    ['screening_test', 'HCV',     'Hepatitis C (Anti-HCV)',     json_encode(['mandatory'=>true,'default_method'=>'ELISA / Chemiluminescence']), 3],
    ['screening_test', 'SYPHILIS','Syphilis (VDRL / TPHA)',     json_encode(['mandatory'=>true,'default_method'=>'RPR / TPHA Rapid']), 4],
    ['screening_test', 'MALARIA', 'Malaria Parasite (MP)',      json_encode(['mandatory'=>true,'default_method'=>'ICT Antigen / Microscopy']), 5],

    // Deferral Reasons
    ['deferral_reason', 'LOW_HB',       'Low Hemoglobin',                     json_encode(['type'=>'Temporary','default_days'=>30]), 1],
    ['deferral_reason', 'LOW_WEIGHT',   'Underweight (< 50 kg)',              json_encode(['type'=>'Temporary','default_days'=>30]), 2],
    ['deferral_reason', 'RECENT_DON',   'Recent Donation Interval Not Met',   json_encode(['type'=>'Temporary','default_days'=>60]), 3],
    ['deferral_reason', 'MEDICATION',   'Recent Antibiotic / Medication',     json_encode(['type'=>'Temporary','default_days'=>14]), 4],
    ['deferral_reason', 'FEVER_INF',    'Active Fever / Acute Infection',     json_encode(['type'=>'Temporary','default_days'=>14]), 5],
    ['deferral_reason', 'SURGERY_TAT',  'Recent Surgery / Tattoo / Piercing', json_encode(['type'=>'Temporary','default_days'=>180]), 6],
    ['deferral_reason', 'CHRONIC_PERM', 'Permanent Medical Contraindication', json_encode(['type'=>'Permanent','default_days'=>0]), 7],
    ['deferral_reason', 'TTI_REACT',    'Prior Reactive TTI Screening',       json_encode(['type'=>'Permanent','default_days'=>0]), 8],

    // Expense Categories
    ['expense_category', 'LAB_SUPPLIES', 'Lab supplies', null, 1],
    ['expense_category', 'BLOOD_BAGS',   'Blood bags', null, 2],
    ['expense_category', 'REAGENTS',     'Reagents', null, 3],
    ['expense_category', 'EQUIPMENT',    'Equipment', null, 4],
    ['expense_category', 'MAINTENANCE',  'Maintenance', null, 5],
    ['expense_category', 'ELECTRICITY',  'Electricity', null, 6],
    ['expense_category', 'STAFF',        'Staff expenses', null, 7],
    ['expense_category', 'TRANSPORT',    'Transport', null, 8],
    ['expense_category', 'OTHER',        'Other', null, 9],

    // Payment Methods
    ['payment_method', 'CASH',   'Cash', null, 1],
    ['payment_method', 'BANK',   'Bank Transfer', null, 2],
    ['payment_method', 'ONLINE', 'Online Transfer / IBFT', null, 3],
    ['payment_method', 'CHEQUE', 'Cheque / Pay Order', null, 4],
    ['payment_method', 'DUE',    'Due', null, 5],

    // Incident Categories
    ['incident_category', 'COLLECTION', 'Blood collection incident', null, 1],
    ['incident_category', 'REACTION',   'Donor reaction', null, 2],
    ['incident_category', 'LAB',        'Laboratory incident', null, 3],
    ['incident_category', 'TEMP_EXC',   'Temperature excursion', null, 4],
    ['incident_category', 'BAG_DAMAGE', 'Blood bag damage', null, 5],
    ['incident_category', 'LABELING',   'Incorrect labeling', null, 6],
    ['incident_category', 'TRANSFUSION','Transfusion incident', null, 7],
    ['incident_category', 'INV_DISC',   'Inventory discrepancy', null, 8],
    ['incident_category', 'EQUIP_FAIL', 'Equipment failure', null, 9],
    ['incident_category', 'OTHER',      'Other', null, 10],

    // Notification Templates
    ['notification_template', 'THANK_YOU', 'Donation Thank-You', json_encode(['template'=>'Dear {donor_name}, thank you for donating blood ({donation_code}) at {blood_bank_name}. Your gift saves lives!']), 1],
    ['notification_template', 'CERT_READY', 'Certificate Available', json_encode(['template'=>'Dear {donor_name}, your donor certificate {certificate_number} is ready at {blood_bank_name}.']), 2],
    ['notification_template', 'ELIGIBILITY', 'Eligibility Reminder', json_encode(['template'=>'Dear {donor_name}, you are now eligible to donate blood again. Thank you for being a regular lifesaver!']), 3],
    ['notification_template', 'EMERGENCY_REQ', 'Emergency Donor Request', json_encode(['template'=>'URGENT: {blood_group} blood needed at {blood_bank_name} ({phone}). If available to donate, please contact us immediately.']), 4],
    ['notification_template', 'LOW_STOCK', 'Stock Shortage Alert', json_encode(['template'=>'ALERT: Critical stock level for {blood_group} ({component}) - Available: {qty} units.']), 5],
];

$stmtLk = $conn->prepare("INSERT INTO dynamic_lookup_items (lookup_group, item_code, item_label, meta_json, sort_order) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE item_label=VALUES(item_label), meta_json=VALUES(meta_json), sort_order=VALUES(sort_order)");
foreach ($lookups as $lk) {
    $stmtLk->bind_param('ssssi', $lk[0], $lk[1], $lk[2], $lk[3], $lk[4]);
    $stmtLk->execute();
}
$stmtLk->close();

echo "Database schema and seed completed successfully.\n";
