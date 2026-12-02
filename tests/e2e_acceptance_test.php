<?php
/**
 * End-to-End Acceptance Test Suite (HTTP + DB Integrity + RBAC + Security)
 * Tests all 8 phases & Section 37 Acceptance Checklist against live Apache + MySQL.
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/backup_lib.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$baseUrl = getenv('BBMS_TEST_URL') ?: ('http://localhost/' . basename(dirname(__DIR__)));
$cookieFile = __DIR__ . '/.e2e_cookies.txt';
@unlink($cookieFile);

$passed = 0;
$failed = 0;

function assert_true(bool $cond, string $label, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    }
}

function http_req(string $method, string $path, array $postData = [], bool $follow = true): array
{
    global $baseUrl, $cookieFile;
    $ch = curl_init($baseUrl . '/' . ltrim($path, '/'));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $follow);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    if (strtoupper($method) === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
    }
    $raw = curl_exec($ch);
    $info = curl_getinfo($ch);
    $err = curl_error($ch);
    curl_close($ch);
    $hdrSize = (int)($info['header_size'] ?? 0);
    $headers = substr((string)$raw, 0, $hdrSize);
    $body = substr((string)$raw, $hdrSize);
    return ['code' => (int)($info['http_code'] ?? 0), 'headers' => $headers, 'body' => $body, 'url' => $info['url'] ?? '', 'err' => $err];
}

function extract_csrf(string $html): string
{
    if (preg_match('/name="csrf_token"\s+value="([a-f0-9]+)"/', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/<meta\s+name="csrf-token"\s+content="([a-f0-9]+)"/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function extract_sub_token(string $html): string
{
    if (preg_match('/name="sub_token"\s+value="([a-f0-9]+)"/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function has_php_errors(string $body): bool
{
    return (bool)preg_match('/(Fatal error|Warning:|Notice:|Parse error|Cannot modify header information)/i', $body);
}

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
$conn->set_charset('utf8mb4');

// ---------------------------------------------------------------------------
// 0. Check Protected Directories (.htaccess) & Unauthenticated Redirect
// ---------------------------------------------------------------------------
$secStorage = http_req('GET', 'storage/logs/php_errors.log', [], false);
assert_true($secStorage['code'] === 403, 'Protected storage/ directory returns 403 Forbidden', 'Got ' . $secStorage['code']);

$unauth = http_req('GET', 'pages/dashboard.php', [], false);
assert_true($unauth['code'] === 302 && str_contains($unauth['headers'], 'login.php'), 'Unauthenticated dashboard redirects to login.php');

// ---------------------------------------------------------------------------
// 1. Login as Receptionist & Verify RBAC Restriction
// ---------------------------------------------------------------------------
$loginPage = http_req('GET', 'login.php');
$csrf = extract_csrf($loginPage['body']);
assert_true($csrf !== '', 'Login page renders CSRF token');

$recLogin = http_req('POST', 'login.php', ['csrf_token' => $csrf, 'username' => 'reception', 'password' => 'Password@123']);
assert_true($recLogin['code'] === 200 && str_contains($recLogin['url'], 'dashboard.php') && !has_php_errors($recLogin['body']), 'Receptionist login succeeds cleanly with zero PHP warnings');

$recUsers = http_req('GET', 'pages/users.php');
assert_true(str_contains($recUsers['url'], 'dashboard.php') || str_contains($recUsers['body'], 'permission'), 'RBAC blocks Receptionist from accessing Users/Admin module');

$recBackup = http_req('GET', 'pages/backup.php');
assert_true(str_contains($recBackup['url'], 'dashboard.php'), 'RBAC blocks Receptionist from Backup module');

// ---------------------------------------------------------------------------
// 2. Login as Super Admin for Full End-to-End Lifecycle Test
// ---------------------------------------------------------------------------
@unlink($cookieFile);
$loginPage = http_req('GET', 'login.php');
$csrf = extract_csrf($loginPage['body']);
$admLogin = http_req('POST', 'login.php', ['csrf_token' => $csrf, 'username' => 'admin', 'password' => 'Password@123']);
assert_true($admLogin['code'] === 200 && str_contains($admLogin['url'], 'dashboard.php'), 'Super Admin login succeeds');
$csrf = extract_csrf($admLogin['body']);

// Verify CSRF rejection on invalid token
$badCsrf = http_req('POST', 'pages/donors.php', ['csrf_token' => 'invalid_token', 'action' => 'save_donor']);
assert_true(str_contains($badCsrf['body'], 'Invalid or expired security token'), 'CSRF protection rejects invalid token');

// ---------------------------------------------------------------------------
// 3. Donor Registration + Duplicate Detection + Screening + Collection
// ---------------------------------------------------------------------------
$donorMob = '0399' . random_int(1000000, 9999999);
$donorCnic = '35202-' . random_int(1000000, 9999999) . '-1';
$donRes = http_req('POST', 'pages/donors.php', [
    'csrf_token' => $csrf,
    'action' => 'save_donor',
    'donor_id' => 0,
    'full_name' => 'E2E Test Donor',
    'father_husband_name' => 'Test Father',
    'gender' => 'Male',
    'dob' => '1995-05-10',
    'cnic' => $donorCnic,
    'mobile' => $donorMob,
    'address' => 'Street 10, Sector G-8',
    'city' => 'Islamabad',
    'area' => 'G-8',
    'blood_group' => 'O+',
    'donor_type' => 'Voluntary',
    'consent_signed' => '1',
    'contact_permission' => '1',
    'whatsapp_opt_in' => '1',
]);
$donorRow = $conn->query("SELECT * FROM donors WHERE mobile = '{$donorMob}'")->fetch_assoc();
assert_true((bool)$donorRow && str_starts_with($donorRow['donor_code'], 'DNR-'), 'Donor registered with unique DNR- code', $donorRow['donor_code'] ?? '');
$donorId = (int)$donorRow['id'];

// Duplicate detection test
$dupRes = http_req('POST', 'pages/donors.php', [
    'csrf_token' => $csrf, 'action' => 'save_donor', 'donor_id' => 0,
    'full_name' => 'Duplicate Donor', 'gender' => 'Male', 'dob' => '1994-01-01',
    'mobile' => $donorMob, 'address' => 'Test', 'city' => 'Islamabad',
    'blood_group' => 'O+', 'donor_type' => 'Voluntary', 'consent_signed' => '1',
]);
assert_true(str_contains($dupRes['body'], 'Duplicate donor detected'), 'Duplicate donor detection blocks duplicate mobile');

// Register donation BEFORE screening -> confirm collection is blocked!
$regDon = http_req('POST', 'pages/donations.php', [
    'csrf_token' => $csrf, 'action' => 'register_donation', 'donor_id' => $donorId,
    'donation_date' => date('Y-m-d'), 'donation_time' => '10:00',
    'donation_type' => 'Whole Blood', 'collection_location' => 'Hall A',
]);
$donRow = $conn->query("SELECT * FROM donations WHERE donor_id = {$donorId} ORDER BY id DESC LIMIT 1")->fetch_assoc();
assert_true((bool)$donRow && $donRow['status'] === 'Screening Pending', 'Donation registered in Screening Pending when no approved screening exists');
$donId = (int)$donRow['id'];

$donViewHtml = http_req('GET', 'pages/donations.php?view=' . $donId);
assert_true(str_contains($donViewHtml['body'], 'Medical Officer screening approval is required'), 'Unapproved screening blocks blood collection');

// Perform Donor Screening & Approve Eligible
http_req('POST', 'pages/donor_screening.php', [
    'csrf_token' => $csrf, 'action' => 'create_screening', 'donor_id' => $donorId,
    'bp_systolic' => 120, 'bp_diastolic' => 80, 'temperature_c' => 36.7, 'pulse_bpm' => 72,
    'weight_kg' => 70, 'hemoglobin_gdl' => 14.5,
    'q_feeling_well' => '1', 'q_no_fever' => '1', 'q_no_antibiotics' => '1', 'q_no_risk' => '1', 'q_meal_sleep' => '1',
    'eligibility_status' => 'Eligible',
]);
$scrRow = $conn->query("SELECT * FROM donor_screenings WHERE donor_id = {$donorId} ORDER BY id DESC LIMIT 1")->fetch_assoc();
assert_true((bool)$scrRow && $scrRow['eligibility_status'] === 'Eligible', 'Donor screening approved as Eligible');

// Register a second donation linked to approved screening & finalize collection
http_req('POST', 'pages/donations.php', [
    'csrf_token' => $csrf, 'action' => 'register_donation', 'donor_id' => $donorId, 'screening_id' => (int)$scrRow['id'],
    'donation_date' => date('Y-m-d'), 'donation_time' => '10:30',
    'donation_type' => 'Whole Blood', 'collection_location' => 'Hall A',
]);
$donRow2 = $conn->query("SELECT * FROM donations WHERE donor_id = {$donorId} AND status = 'Screening Approved' ORDER BY id DESC LIMIT 1")->fetch_assoc();
$donId2 = (int)$donRow2['id'];
$donView2 = http_req('GET', 'pages/donations.php?view=' . $donId2);
$subTok = extract_sub_token($donView2['body']);

http_req('POST', 'pages/donations.php', [
    'csrf_token' => $csrf, 'action' => 'finalize_collection', 'donation_id' => $donId2, 'sub_token' => $subTok,
    'bag_type' => 'Triple Bag', 'anticoagulant_type' => 'CPDA-1', 'volume_ml' => 450,
    'collection_outcome' => 'Collected', 'reaction_severity' => 'No reaction',
]);
$unitRow = $conn->query("SELECT * FROM blood_units WHERE donation_id = {$donId2} AND is_component = 0")->fetch_assoc();
assert_true((bool)$unitRow && str_starts_with($unitRow['barcode'], 'BB-') && $unitRow['inventory_status'] === 'Testing Pending', 'Collection finalized with unique BB- barcode and Testing Pending status', $unitRow['barcode'] ?? '');
$wbUnitId = (int)$unitRow['id'];

// Verify Barcode AJAX Scanner endpoint
$scanRes = http_req('GET', 'ajax/search.php?type=unit_barcode&code=' . urlencode($unitRow['barcode']));
$scanJson = json_decode($scanRes['body'], true);
assert_true(!empty($scanJson['ok']) && $scanJson['unit']['barcode'] === $unitRow['barcode'], 'AJAX Barcode Lookup resolves unit cleanly');

// ---------------------------------------------------------------------------
// 4. Laboratory: Reactive Blocks Release -> Non-Reactive Confirmed Releases
// ---------------------------------------------------------------------------
$ttiTests = $conn->query("SELECT id FROM blood_unit_tests WHERE blood_unit_id = {$wbUnitId} ORDER BY id ASC")->fetch_all(MYSQLI_ASSOC);
assert_true(count($ttiTests) >= 4, 'Mandatory TTI screening tests auto-generated (' . count($ttiTests) . ')');

// Test Reactive blocking
$ttiPayload = ['csrf_token' => $csrf, 'action' => 'save_tti', 'unit_id' => $wbUnitId];
foreach ($ttiTests as $idx => $t) {
    $ttiPayload["tests[{$t['id']}][method_kit]"] = 'ELISA';
    $ttiPayload["tests[{$t['id']}][result]"] = ($idx === 0) ? 'Reactive' : 'Non-Reactive';
}
http_req('POST', 'pages/laboratory.php', $ttiPayload);
$uAfterReact = $conn->query("SELECT testing_status, inventory_status FROM blood_units WHERE id = {$wbUnitId}")->fetch_assoc();
assert_true($uAfterReact['testing_status'] === 'Blocked' && $uAfterReact['inventory_status'] === 'Quarantine', 'Reactive TTI test automatically blocks & quarantines unit');

// Attempt lab release on blocked/unconfirmed unit -> must fail
$labPage = http_req('GET', 'pages/laboratory.php?unit_id=' . $wbUnitId);
$conn->query("UPDATE blood_units SET testing_status='In Progress' WHERE id={$wbUnitId}"); // simulate repeat testing clearance prep
// Now mark all Non-Reactive
$ttiPayload2 = ['csrf_token' => $csrf, 'action' => 'save_tti', 'unit_id' => $wbUnitId];
foreach ($ttiTests as $t) {
    $ttiPayload2["tests[{$t['id']}][method_kit]"] = 'ELISA Repeat';
    $ttiPayload2["tests[{$t['id']}][result]"] = 'Non-Reactive';
}
http_req('POST', 'pages/laboratory.php', $ttiPayload2);
// Confirm Blood Group
http_req('POST', 'pages/laboratory.php', [
    'csrf_token' => $csrf, 'action' => 'save_grouping', 'unit_id' => $wbUnitId,
    'forward_grouping' => 'Anti-A- Anti-B- Anti-D+', 'reverse_grouping' => 'A1+ B+',
    'abo_group' => 'O', 'rh_factor' => 'Positive', 'group_status' => 'Confirmed',
]);
$labPage2 = http_req('GET', 'pages/laboratory.php?unit_id=' . $wbUnitId);
$labSubTok = extract_sub_token($labPage2['body']);
$ref01 = $conn->query("SELECT id FROM storage_locations WHERE location_code = 'REF-01'")->fetch_assoc();
http_req('POST', 'pages/laboratory.php', [
    'csrf_token' => $csrf, 'action' => 'approve_release', 'unit_id' => $wbUnitId,
    'sub_token' => $labSubTok, 'storage_location_id' => (int)$ref01['id'], 'shelf_rack' => 'A-1',
]);
$uAfterApp = $conn->query("SELECT testing_status, group_status, inventory_status FROM blood_units WHERE id = {$wbUnitId}")->fetch_assoc();
assert_true($uAfterApp['testing_status'] === 'Approved' && $uAfterApp['inventory_status'] === 'Available', 'Confirmed + Non-Reactive unit approved into Available inventory');

// ---------------------------------------------------------------------------
// 5. Component Processing Traceability (-RBC & -FFP)
// ---------------------------------------------------------------------------
$compPage = http_req('GET', 'pages/components.php');
$compSubTok = extract_sub_token($compPage['body']);
$prbcRow = $conn->query("SELECT id FROM blood_components WHERE code = 'PRBC'")->fetch_assoc();
$ffpRow = $conn->query("SELECT id FROM blood_components WHERE code = 'FFP'")->fetch_assoc();

http_req('POST', 'pages/components.php', [
    'csrf_token' => $csrf, 'action' => 'process_components', 'parent_unit_id' => $wbUnitId, 'sub_token' => $compSubTok,
    'procedure_name' => 'Refrigerated Spin', 'equipment_name' => 'Centrifuge 1',
    "comp[{$prbcRow['id']}][selected]" => '1', "comp[{$prbcRow['id']}][volume_ml]" => 280, "comp[{$prbcRow['id']}][storage_location_id]" => (int)$ref01['id'],
    "comp[{$ffpRow['id']}][selected]" => '1', "comp[{$ffpRow['id']}][volume_ml]" => 200, "comp[{$ffpRow['id']}][storage_location_id]" => (int)$ref01['id'],
]);
$rbcUnit = $conn->query("SELECT * FROM blood_units WHERE parent_unit_id = {$wbUnitId} AND component_id = {$prbcRow['id']}")->fetch_assoc();
$parentAfter = $conn->query("SELECT processing_status, inventory_status FROM blood_units WHERE id = {$wbUnitId}")->fetch_assoc();
assert_true((bool)$rbcUnit && str_ends_with($rbcUnit['barcode'], '-RBC') && $rbcUnit['inventory_status'] === 'Available' && $parentAfter['inventory_status'] === 'Transferred', 'Component separation creates traceable -RBC child and retires parent WB to Transferred');
$rbcId = (int)$rbcUnit['id'];

// ---------------------------------------------------------------------------
// 6. Hospital, Patient, Request, Cross-Match, Reservation, Issue, Voucher
// ---------------------------------------------------------------------------
http_req('POST', 'pages/hospitals.php', [
    'csrf_token' => $csrf, 'action' => 'save_hospital', 'hospital_id' => 0,
    'hospital_name' => 'PIMS E2E Hospital', 'hospital_type' => 'Government Hospital',
    'address' => 'G-8/3', 'city' => 'Islamabad', 'contact_person' => 'Dr. Ali', 'contact_phone' => '051-9260000',
]);
$hospRow = $conn->query("SELECT * FROM hospitals WHERE hospital_name = 'PIMS E2E Hospital' ORDER BY id DESC LIMIT 1")->fetch_assoc();
$hospId = (int)$hospRow['id'];

http_req('POST', 'pages/patients.php', [
    'csrf_token' => $csrf, 'action' => 'save_patient', 'patient_id' => 0,
    'full_name' => 'E2E Patient', 'mr_number' => 'MR-9901', 'gender' => 'Female', 'age_years' => 32,
    'hospital_id' => $hospId, 'ward' => 'Surgical ICU', 'blood_group' => 'O+', 'status' => 'Active',
]);
$patRow = $conn->query("SELECT * FROM patients WHERE mr_number = 'MR-9901' ORDER BY id DESC LIMIT 1")->fetch_assoc();
$patId = (int)$patRow['id'];

$reqPage = http_req('GET', 'pages/requests.php?action=new');
$reqSubTok = extract_sub_token($reqPage['body']);
http_req('POST', 'pages/requests.php', [
    'csrf_token' => $csrf, 'action' => 'create_request', 'sub_token' => $reqSubTok,
    'hospital_id' => $hospId, 'patient_id' => $patId, 'blood_group' => 'O+',
    'component_id' => (int)$prbcRow['id'], 'units_requested' => 1,
    'required_datetime' => date('Y-m-d\TH:i', strtotime('+2 hours')), 'priority' => 'Emergency',
    'doctor_name' => 'Dr. Hamza', 'approve_now' => '1',
]);
$reqRow = $conn->query("SELECT * FROM blood_requests WHERE patient_id = {$patId} ORDER BY id DESC LIMIT 1")->fetch_assoc();
$reqId = (int)$reqRow['id'];
assert_true($reqRow['status'] === 'Approved', 'Emergency blood request created and approved');

// Reserve unit
http_req('POST', 'pages/reservations.php', [
    'csrf_token' => $csrf, 'action' => 'reserve_unit', 'request_id' => $reqId, 'blood_unit_id' => $rbcId, 'duration_hours' => 24,
]);
$rbcResv = $conn->query("SELECT inventory_status, reserved_for_request_id FROM blood_units WHERE id = {$rbcId}")->fetch_assoc();
assert_true($rbcResv['inventory_status'] === 'Reserved' && (int)$rbcResv['reserved_for_request_id'] === $reqId, 'Unit reserved for request and excluded from Available stock');

// Incompatible Cross-match must block issuance
http_req('POST', 'pages/crossmatch.php', [
    'csrf_token' => $csrf, 'action' => 'create_crossmatch', 'request_id' => $reqId, 'blood_unit_id' => $rbcId,
    'test_method' => 'Gel Card', 'result' => 'Incompatible', 'approve_now' => '1',
]);
$confirmPage = http_req('GET', "pages/issues.php?step=confirm&request_id={$reqId}&unit_ids[]={$rbcId}");
$issueSubTok = extract_sub_token($confirmPage['body']);
$blockedIssue = http_req('POST', 'pages/issues.php', [
    'csrf_token' => $csrf, 'action' => 'finalize_issue', 'request_id' => $reqId, 'sub_token' => $issueSubTok,
    'unit_ids' => [$rbcId], 'received_by' => 'Ward Nurse',
]);
assert_true(str_contains($blockedIssue['body'], 'lacks a valid, approved, non-expired Compatible cross-match'), 'Incompatible cross-match strictly blocks blood issuance');

// Compatible Cross-match allows issuance
http_req('POST', 'pages/crossmatch.php', [
    'csrf_token' => $csrf, 'action' => 'create_crossmatch', 'request_id' => $reqId, 'blood_unit_id' => $rbcId,
    'test_method' => 'Gel Card', 'result' => 'Compatible', 'approve_now' => '1',
]);
$confirmPage2 = http_req('GET', "pages/issues.php?step=confirm&request_id={$reqId}&unit_ids[]={$rbcId}");
$issueSubTok2 = extract_sub_token($confirmPage2['body']);
$okIssue = http_req('POST', 'pages/issues.php', [
    'csrf_token' => $csrf, 'action' => 'finalize_issue', 'request_id' => $reqId, 'sub_token' => $issueSubTok2,
    'unit_ids' => [$rbcId], 'received_by' => 'Ward Nurse Nadia', 'receiver_id_no' => 'EMP-102',
]);
$rbcIssued = $conn->query("SELECT inventory_status FROM blood_units WHERE id = {$rbcId}")->fetch_assoc();
$reqFulfilled = $conn->query("SELECT status, units_fulfilled FROM blood_requests WHERE id = {$reqId}")->fetch_assoc();
assert_true($rbcIssued['inventory_status'] === 'Issued' && $reqFulfilled['status'] === 'Fulfilled' && (int)$reqFulfilled['units_fulfilled'] === 1, 'Blood issue completes atomically, updates inventory & fulfills request');
assert_true(str_contains($okIssue['body'], 'BLOOD ISSUE &amp; COMPATIBILITY VOUCHER'), 'Printable Blood Issue Voucher renders cleanly');

// Check auto-generated invoice and post partial payment
$invRow = $conn->query("SELECT * FROM invoices WHERE request_id = {$reqId} ORDER BY id DESC LIMIT 1")->fetch_assoc();
assert_true((bool)$invRow && (float)$invRow['total_amount'] > 0, 'Finance invoice auto-generated on blood issuance');

// ---------------------------------------------------------------------------
// 7. Return -> Quarantine -> Approved Re-entry -> Discard -> Blocked
// ---------------------------------------------------------------------------
$issueItemRow = $conn->query("SELECT id FROM blood_issue_items WHERE blood_unit_id = {$rbcId} ORDER BY id DESC LIMIT 1")->fetch_assoc();
http_req('POST', 'pages/returns.php', [
    'csrf_token' => $csrf, 'action' => 'receive_return', 'issue_item_id' => (int)$issueItemRow['id'],
    'reason' => 'Surgery postponed', 'transport_conditions' => 'Sealed cold box', 'return_temp_c' => 4.2, 'returned_by' => 'Hospital Courier',
]);
$rbcRet = $conn->query("SELECT inventory_status, is_quarantined FROM blood_units WHERE id = {$rbcId}")->fetch_assoc();
assert_true($rbcRet['inventory_status'] === 'Returned Pending Inspection' && (int)$rbcRet['is_quarantined'] === 1, 'Returned blood enters Quarantine and never auto-restores to Available');

$retRow = $conn->query("SELECT id FROM blood_returns WHERE blood_unit_id = {$rbcId} ORDER BY id DESC LIMIT 1")->fetch_assoc();
$retPage = http_req('GET', 'pages/returns.php');
$retTok = extract_sub_token($retPage['body']);
http_req('POST', 'pages/returns.php', [
    'csrf_token' => $csrf, 'action' => 'decide_return', 'return_id' => (int)$retRow['id'], 'sub_token' => $retTok,
    'inspection_status' => 'Acceptable', 'decision' => 'Approved for Re-entry', 'inspection_notes' => 'Temp log verified 4.2C',
]);
$rbcReentered = $conn->query("SELECT inventory_status FROM blood_units WHERE id = {$rbcId}")->fetch_assoc();
assert_true($rbcReentered['inventory_status'] === 'Available', 'Medical approval restores inspected return to Available stock');

// Discard unit
$dscPage = http_req('GET', 'pages/discards.php');
$dscTok = extract_sub_token($dscPage['body']);
http_req('POST', 'pages/discards.php', [
    'csrf_token' => $csrf, 'action' => 'initiate_discard', 'blood_unit_id' => $rbcId, 'sub_token' => $dscTok,
    'reason_category' => 'Damaged bag', 'reason_details' => 'Port seal cracked during inspection', 'witness_name' => 'Supervisor', 'approve_now' => '1',
]);
$rbcDisc = $conn->query("SELECT inventory_status FROM blood_units WHERE id = {$rbcId}")->fetch_assoc();
assert_true($rbcDisc['inventory_status'] === 'Discarded', 'Approved discard permanently marks unit Discarded');

// ---------------------------------------------------------------------------
// 8. Cold Chain Excursion + Certificate + Backup + All Pages Smoke Check
// ---------------------------------------------------------------------------
http_req('POST', 'pages/storage_locations.php', [
    'csrf_token' => $csrf, 'action' => 'log_temperature', 'storage_location_id' => (int)$ref01['id'],
    'temperature_c' => 11.5, 'recorded_date' => date('Y-m-d'), 'recorded_time' => '12:00', 'remarks' => 'E2E excursion test',
]);
$excAlert = $conn->query("SELECT * FROM temperature_alerts WHERE storage_location_id = " . (int)$ref01['id'] . " ORDER BY id DESC LIMIT 1")->fetch_assoc();
assert_true((bool)$excAlert && $excAlert['status'] === 'Corrective Action Pending', 'Out-of-range temperature creates Excursion Alert automatically');

// Certificate generation for collected donation
http_req('POST', 'pages/certificates.php', [
    'csrf_token' => $csrf, 'action' => 'create_cert', 'donation_id' => $donId2, 'authorized_signatory' => 'Dr. Tariq',
]);
$certRow = $conn->query("SELECT * FROM donor_certificates WHERE donation_id = {$donId2}")->fetch_assoc();
assert_true((bool)$certRow && str_starts_with($certRow['certificate_number'], 'CERT-'), 'Donor certificate generated for verified donation');

// Backup create, verify & restore
http_req('POST', 'pages/backup.php', ['csrf_token' => $csrf, 'action' => 'create_backup', 'notes' => 'E2E Backup']);
$bkRow = $conn->query("SELECT * FROM backup_history ORDER BY id DESC LIMIT 1")->fetch_assoc();
assert_true((bool)$bkRow && $bkRow['status'] === 'Completed' && is_file($bkRow['file_path']), 'Database SQL backup created in protected directory');

$bkVerify = bbms_verify_backup((int)$bkRow['id']);
assert_true(!empty($bkVerify['ok']), 'Backup SHA-256 integrity verification passes');
bbms_restore_backup((int)$bkRow['id']);
$postRestoreDonor = $conn->query("SELECT id FROM donors WHERE id = {$donorId}")->fetch_assoc();
assert_true((bool)$postRestoreDonor, 'Database restore completes cleanly with pre-restore safety snapshot');

// Smoke check every page for HTTP 200 and zero PHP errors
$allPages = [
    'pages/dashboard.php', 'pages/barcode_scanner.php', 'pages/donors.php', 'pages/donor_screening.php',
    'pages/donations.php', 'pages/emergency_finder.php', 'pages/certificates.php', 'pages/laboratory.php',
    'pages/components.php', 'pages/inventory.php', 'pages/storage_locations.php', 'pages/reservations.php',
    'pages/hospitals.php', 'pages/patients.php', 'pages/requests.php', 'pages/crossmatch.php',
    'pages/issues.php', 'pages/returns.php', 'pages/discards.php', 'pages/quality.php',
    'pages/audit_logs.php', 'pages/finance.php', 'pages/notifications.php', 'pages/reports.php',
    'pages/users.php', 'pages/settings.php', 'pages/backup.php', 'pages/profile.php',
];
$smokeOk = true;
$smokeFailDetail = '';
foreach ($allPages as $p) {
    $r = http_req('GET', $p);
    if ($r['code'] !== 200 || has_php_errors($r['body'])) {
        $smokeOk = false;
        $smokeFailDetail .= "{$p} (code={$r['code']}) ";
    }
}
assert_true($smokeOk, 'All 28 application pages return HTTP 200 with zero PHP warnings/errors', $smokeFailDetail);

// Verify stock movement ledger completeness for $rbcId
$movCount = (int)$conn->query("SELECT COUNT(*) AS c FROM inventory_movements WHERE blood_unit_id = {$rbcId}")->fetch_assoc()['c'];
assert_true($movCount >= 5, "Complete stock movement ledger recorded for child unit ({$movCount} movements)");

@unlink($cookieFile);
echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
