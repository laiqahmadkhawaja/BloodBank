<?php
define('IS_AJAX_REQUEST', true);
require_once __DIR__ . '/../includes/init.php';
require_login();

$type = $_GET['type'] ?? '';
$q = trim((string)($_GET['q'] ?? ''));

if ($type === 'donors') {
    require_perm('donors.view');
    $like = '%' . $q . '%';
    $rows = db_fetch_all(
        "SELECT id, donor_code, full_name, mobile, cnic, blood_group, status, last_donation_date, next_eligible_date
         FROM donors
         WHERE is_deleted = 0 AND (donor_code LIKE ? OR full_name LIKE ? OR mobile LIKE ? OR cnic LIKE ? OR blood_group LIKE ?)
         ORDER BY id DESC LIMIT 15",
        [$like, $like, $like, $like, $like]
    );
    json_response(['ok' => true, 'results' => $rows]);
}

if ($type === 'patients') {
    require_perm('patients.view');
    $like = '%' . $q . '%';
    $rows = db_fetch_all(
        "SELECT p.id, p.patient_code, p.full_name, p.mr_number, p.blood_group, h.hospital_name
         FROM patients p
         LEFT JOIN hospitals h ON h.id = p.hospital_id
         WHERE p.is_deleted = 0 AND (p.patient_code LIKE ? OR p.full_name LIKE ? OR p.mr_number LIKE ?)
         ORDER BY p.id DESC LIMIT 15",
        [$like, $like, $like]
    );
    json_response(['ok' => true, 'results' => $rows]);
}

if ($type === 'unit_barcode') {
    require_perm('inventory.view');
    $code = trim((string)($_GET['code'] ?? ''));
    if ($code === '') {
        json_response(['ok' => false, 'error' => 'Please provide a barcode or unit code.'], 400);
    }
    $unit = db_fetch_one(
        "SELECT bu.*, bc.name AS component_name, bc.short_code, sl.location_name, sl.location_code,
                d.donor_code, d.full_name AS donor_name, don.donation_code
         FROM blood_units bu
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         INNER JOIN donors d ON d.id = bu.donor_id
         INNER JOIN donations don ON don.id = bu.donation_id
         LEFT JOIN storage_locations sl ON sl.id = bu.storage_location_id
         WHERE bu.is_deleted = 0 AND (bu.barcode = ? OR bu.unit_code = ?) LIMIT 1",
        [$code, $code]
    );
    if (!$unit) {
        json_response(['ok' => false, 'error' => 'No blood unit found matching barcode: ' . $code], 404);
    }
    json_response(['ok' => true, 'unit' => $unit]);
}

if ($type === 'check_donor_duplicate') {
    require_perm('donors.view');
    $mobile = trim((string)($_GET['mobile'] ?? ''));
    $cnic = trim((string)($_GET['cnic'] ?? ''));
    $excludeId = (int)($_GET['exclude_id'] ?? 0);
    $dups = [];
    if ($mobile !== '') {
        $dups = array_merge($dups, db_fetch_all("SELECT id, donor_code, full_name, mobile, cnic FROM donors WHERE is_deleted = 0 AND mobile = ? AND id != ?", [$mobile, $excludeId], 'si'));
    }
    if ($cnic !== '') {
        $dups = array_merge($dups, db_fetch_all("SELECT id, donor_code, full_name, mobile, cnic FROM donors WHERE is_deleted = 0 AND cnic = ? AND id != ?", [$cnic, $excludeId], 'si'));
    }
    json_response(['ok' => true, 'duplicates' => $dups]);
}

json_response(['ok' => false, 'error' => 'Unknown search type.'], 400);
