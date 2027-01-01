<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('patients.view');

$bloodGroups = get_blood_groups();
$hospitals = db_fetch_all("SELECT id, hospital_code, hospital_name FROM hospitals WHERE is_deleted = 0 AND status = 'Active' ORDER BY hospital_name ASC");
$canRestricted = has_perm('patients.view_restricted');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_patient') {
        $pid = (int)($_POST['patient_id'] ?? 0);
        require_perm($pid > 0 ? 'patients.edit' : 'patients.create');

        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $mrNumber = trim((string)($_POST['mr_number'] ?? ''));
        $gender = trim((string)($_POST['gender'] ?? 'Male'));
        $dob = trim((string)($_POST['dob'] ?? ''));
        $ageYears = (int)($_POST['age_years'] ?? 0);
        if ($dob !== '' && $ageYears <= 0) {
            $ageYears = (int)calculate_age($dob);
        }
        $hospId = (int)($_POST['hospital_id'] ?? 0) ?: null;
        $ward = trim((string)($_POST['ward'] ?? ''));
        $bed = trim((string)($_POST['bed_number'] ?? ''));
        $consultant = trim((string)($_POST['consultant_name'] ?? ''));
        $bloodGroup = trim((string)($_POST['blood_group'] ?? ''));
        $phone = trim((string)($_POST['contact_phone'] ?? ''));
        $status = in_array($_POST['status'] ?? '', ['Active', 'Discharged', 'Deceased'], true) ? $_POST['status'] : 'Active';
        $diagnosis = $canRestricted ? trim((string)($_POST['diagnosis'] ?? '')) : null;

        if ($fullName === '' || !in_array($bloodGroup, $bloodGroups, true)) {
            set_flash('danger', 'Patient name and valid blood group are required.');
            redirect('pages/patients.php');
        }

        db_begin();
        try {
            if ($pid > 0) {
                $old = db_fetch_one("SELECT * FROM patients WHERE id = ? AND is_deleted = 0", [$pid], 'i');
                $diagSave = $diagnosis !== null ? $diagnosis : ($old['diagnosis'] ?? null);
                db_exec(
                    "UPDATE patients SET full_name=?, mr_number=?, gender=?, dob=?, age_years=?, hospital_id=?, ward=?, bed_number=?, consultant_name=?, blood_group=?, diagnosis=?, contact_phone=?, status=? WHERE id=?",
                    [$fullName, $mrNumber, $gender, ($dob ?: null), $ageYears, $hospId, $ward, $bed, $consultant, $bloodGroup, $diagSave, $phone, $status, $pid],
                    'ssssiisssssssi'
                );
                audit_log('PATIENT_UPDATED', 'patients', $pid, $old['patient_code'] ?? '');
                set_flash('success', 'Patient record updated.');
            } else {
                $code = next_document_number('patient');
                $newId = db_insert(
                    "INSERT INTO patients (patient_code, full_name, mr_number, gender, dob, age_years, hospital_id, ward, bed_number, consultant_name, blood_group, diagnosis, contact_phone, status, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [$code, $fullName, $mrNumber, $gender, ($dob ?: null), $ageYears, $hospId, $ward, $bed, $consultant, $bloodGroup, $diagnosis, $phone, $status, (int)current_user()['id']]
                );
                audit_log('PATIENT_CREATED', 'patients', $newId, $code, null, ['name' => $fullName, 'blood_group' => $bloodGroup]);
                set_flash('success', "Patient {$code} registered.");
            }
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Failed to save patient: ' . $e->getMessage());
        }
        redirect('pages/patients.php');
    } elseif ($action === 'soft_delete') {
        require_perm('patients.delete');
        $pid = (int)($_POST['patient_id'] ?? 0);
        $p = db_fetch_one("SELECT patient_code FROM patients WHERE id = ?", [$pid], 'i');
        if ($p) {
            db_exec("UPDATE patients SET is_deleted = 1, deleted_at = NOW(), deleted_by = ? WHERE id = ?", [(int)current_user()['id'], $pid], 'ii');
            audit_log('PATIENT_SOFT_DELETED', 'patients', $pid, $p['patient_code']);
            set_flash('success', 'Patient soft-deleted.');
        }
        redirect('pages/patients.php');
    }
}

$viewId = (int)($_GET['view'] ?? 0);
if ($viewId > 0) {
    $pat = db_fetch_one("SELECT p.*, h.hospital_name FROM patients p LEFT JOIN hospitals h ON h.id = p.hospital_id WHERE p.id = ? AND p.is_deleted = 0", [$viewId], 'i');
    if (!$pat) {
        set_flash('danger', 'Patient not found.');
        redirect('pages/patients.php');
    }
    $reqs = db_fetch_all("SELECT br.*, bc.short_code FROM blood_requests br INNER JOIN blood_components bc ON bc.id = br.component_id WHERE br.patient_id = ? AND br.is_deleted = 0 ORDER BY br.id DESC", [$viewId], 'i');
    $issues = db_fetch_all(
        "SELECT bi.*, bii.unit_barcode, bii.blood_group, bc.short_code,
                COALESCE(bu.barcode, '') AS stock_bag_no,
                bu.collection_datetime AS stock_coll_dt,
                bu.expiry_date AS stock_exp_dt,
                COALESCE(d.full_name, '') AS stock_donor_name,
                COALESCE(d.donor_type, '') AS stock_donor_type
         FROM blood_issues bi
         INNER JOIN blood_issue_items bii ON bii.issue_id = bi.id
         INNER JOIN blood_components bc ON bc.id = bii.component_id
         LEFT JOIN blood_units bu ON bu.id = bii.blood_unit_id
         LEFT JOIN donors d ON d.id = bu.donor_id
         WHERE bi.patient_id = ? AND bi.status != 'Voided'
         ORDER BY bi.id DESC",
        [$viewId],
        'i'
    );
    $isHospAcctView = (($pat['diagnosis'] ?? '') === 'Hospital Account');
    $firstRepPat = $issues[0]['report_patient_name'] ?? '';
    $firstRepHosp = $issues[0]['report_hospital_name'] ?? '';
    $firstRepAgeSex = $issues[0]['report_patient_age_sex'] ?? '';
    $dispViewName = ($isHospAcctView && $firstRepPat !== '') ? $firstRepPat : (string)$pat['full_name'];

    $page_title = 'Patient: ' . $pat['patient_code'];
    $breadcrumbs = [['label' => 'Patients', 'url' => url('pages/patients.php')], ['label' => $pat['patient_code']]];
    $page_actions = has_perm('requests.create') ? '<a href="' . e(url('pages/requests.php?action=new&patient_id=' . $viewId)) . '" class="btn btn-sm btn-blood"><i class="bi bi-plus-circle me-1"></i>New Blood Request</a>' : '';
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="row g-3">
        <div class="col-lg-5">
            <div class="bbms-card p-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <div>
                        <h2 class="h6 fw-bold mb-0"><?= e($dispViewName) ?></h2>
                        <?php if ($isHospAcctView): ?>
                        <span class="badge bg-primary-subtle text-primary">Party: <?= e($pat['full_name']) ?></span>
                        <?php endif; ?>
                    </div>
                    <?= blood_group_badge($pat['blood_group']) ?>
                </div>
                <dl class="row small mb-0">
                    <dt class="col-5 text-muted">Patient ID</dt><dd class="col-7 fw-bold"><?= e($pat['patient_code']) ?></dd>
                    <dt class="col-5 text-muted">MR Number</dt><dd class="col-7"><?= e($pat['mr_number'] ?: '—') ?></dd>
                    <dt class="col-5 text-muted">Gender / Age</dt><dd class="col-7"><?= e(($isHospAcctView && $firstRepAgeSex !== '') ? $firstRepAgeSex : ($pat['gender'] . ' • ' . (int)$pat['age_years'] . ' yrs')) ?></dd>
                    <dt class="col-5 text-muted">Hospital</dt><dd class="col-7"><?= e(($isHospAcctView && $firstRepHosp !== '') ? $firstRepHosp : ($pat['hospital_name'] ?: '—')) ?></dd>
                    <?php if ($isHospAcctView): ?>
                    <dt class="col-5 text-muted">Party Khata</dt><dd class="col-7 fw-semibold text-primary"><?= e($pat['full_name']) ?></dd>
                    <?php endif; ?>
                    <dt class="col-5 text-muted">Ward / Bed</dt><dd class="col-7"><?= e($pat['ward'] ?: '—') ?> / <?= e($pat['bed_number'] ?: '—') ?></dd>
                    <dt class="col-5 text-muted">Consultant</dt><dd class="col-7"><?= e($pat['consultant_name'] ?: '—') ?></dd>
                    <dt class="col-5 text-muted">Status</dt><dd class="col-7"><?= status_badge($pat['status']) ?></dd>
                    <?php if ($canRestricted): ?>
                    <dt class="col-5 text-danger">Diagnosis (Restricted)</dt><dd class="col-7 text-danger"><?= e($pat['diagnosis'] ?: '—') ?></dd>
                    <?php endif; ?>
                </dl>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="bbms-card p-3 mb-3">
                <h3 class="h6 fw-bold mb-2">Blood Requests</h3>
                <div class="table-responsive">
                    <table class="table table-sm small mb-0">
                        <thead><tr><th>Request #</th><th>Component</th><th>Priority</th><th>Fulfilled</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php if (empty($reqs)): ?>
                            <tr><td colspan="5" class="text-muted text-center py-2">No requests.</td></tr>
                        <?php else: foreach ($reqs as $r): ?>
                            <tr>
                                <td><a href="<?= e(url('pages/requests.php?view=' . $r['id'])) ?>"><?= e($r['request_code']) ?></a></td>
                                <td><?= e($r['short_code']) ?></td>
                                <td><?= priority_badge($r['priority']) ?></td>
                                <td><?= (int)$r['units_fulfilled'] ?> / <?= (int)$r['units_requested'] ?></td>
                                <td><?= status_badge($r['status']) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="bbms-card p-3">
                <h3 class="h6 fw-bold mb-2">Issued / Transfusion History</h3>
                <div class="table-responsive">
                    <table class="table table-sm small mb-0">
                        <thead><tr><th>Issue #</th><th>Bag # (Issued / Stock)</th><th>Source / Stock Dates</th><th>Component</th><th>Date</th><th class="text-end">Report / Bill</th></tr></thead>
                        <tbody>
                        <?php if (empty($issues)): ?>
                            <tr><td colspan="6" class="text-muted text-center py-2">No units issued yet.</td></tr>
                        <?php else: foreach ($issues as $is): ?>
                            <tr>
                                <td>
                                    <a href="<?= e(url('pages/issues.php?voucher=' . $is['id'])) ?>"><?= e($is['issue_code']) ?></a>
                                    <?php if (!empty($is['report_patient_name']) && strcasecmp((string)$is['report_patient_name'], (string)$pat['full_name']) !== 0): ?>
                                    <div class="text-muted" style="font-size:0.74rem;">Patient: <?= e($is['report_patient_name']) ?><?= !empty($is['report_hospital_name']) ? ' (' . e($is['report_hospital_name']) . ')' : '' ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div>Issued: <code><?= e($is['unit_barcode']) ?></code></div>
                                    <?php if (!empty($is['stock_bag_no'])): ?>
                                    <div class="text-muted" style="font-size:0.74rem;">Stock: <code><?= e($is['stock_bag_no']) ?></code></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($is['stock_donor_name'])): ?>
                                    <div class="fw-semibold"><?= e($is['stock_donor_name']) ?> <small class="text-muted">(<?= e($is['stock_donor_type'] === 'External Purchase' ? 'Supplier' : 'Donor') ?>)</small></div>
                                    <?php endif; ?>
                                    <?php if (!empty($is['stock_coll_dt']) || !empty($is['stock_exp_dt'])): ?>
                                    <div class="text-muted" style="font-size:0.74rem;">
                                        <?= !empty($is['stock_coll_dt']) ? 'In: ' . e(format_date((string)$is['stock_coll_dt'])) : '' ?>
                                        <?= !empty($is['stock_exp_dt']) ? ' &bull; Exp: ' . e(format_date((string)$is['stock_exp_dt'])) : '' ?>
                                    </div>
                                    <?php endif; ?>
                                </td>
                                <td><?= blood_group_badge($is['blood_group']) ?> <?= e($is['short_code']) ?></td>
                                <td><?= format_datetime($is['issue_datetime']) ?></td>
                                <td class="text-end text-nowrap">
                                    <a href="<?= e(url('pages/issue_report.php?id=' . (int)$is['id'])) ?>" class="btn btn-sm btn-outline-primary py-0 px-2" title="Open Cross Match Report &amp; Consent Form"><i class="bi bi-file-earmark-medical me-1"></i>Report</a>
                                    <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$is['id'])) ?>" class="btn btn-sm btn-outline-dark py-0 px-1" title="Open Issue Bill"><i class="bi bi-receipt"></i></a>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

$editPat = isset($_GET['edit']) ? db_fetch_one("SELECT * FROM patients WHERE id = ? AND is_deleted = 0", [(int)$_GET['edit']], 'i') : null;
$q = trim((string)($_GET['q'] ?? ''));
$showAllPatients = (($_GET['show'] ?? '') === 'all');
$whereParts = ["p.is_deleted = 0"];
$params = [];
if (!$showAllPatients) {
    // Show actual Blood Bank patients who received blood / crossmatch / separation service (hide pure hospital/empty placeholders)
    $whereParts[] = "(EXISTS (SELECT 1 FROM blood_issues bi WHERE bi.patient_id = p.id AND bi.status != 'Voided') OR COALESCE(p.mr_number, '') != '')";
}
if ($q !== '') {
    $whereParts[] = "(p.patient_code LIKE ? OR p.full_name LIKE ? OR p.mr_number LIKE ? OR COALESCE(p.contact_phone,'') LIKE ? OR COALESCE(h.hospital_name,'') LIKE ?
                      OR EXISTS (SELECT 1 FROM blood_issues bi2 LEFT JOIN blood_issue_items bii2 ON bii2.issue_id = bi2.id LEFT JOIN blood_units bu2 ON bu2.id = bii2.blood_unit_id WHERE bi2.patient_id = p.id AND bi2.status != 'Voided' AND (bii2.unit_barcode LIKE ? OR COALESCE(bu2.barcode,'') LIKE ? OR COALESCE(bi2.report_patient_name,'') LIKE ? OR DATE_FORMAT(bi2.issue_datetime, '%d/%m/%Y') LIKE ? OR bi2.voucher_number LIKE ?)))";
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
}
$where = implode(' AND ', $whereParts);
$patients = db_fetch_all(
    "SELECT p.*, h.hospital_name,
            (SELECT COUNT(DISTINCT bi.id) FROM blood_issues bi WHERE bi.patient_id = p.id AND bi.status != 'Voided') AS issue_count,
            (SELECT MAX(bi.issue_datetime) FROM blood_issues bi WHERE bi.patient_id = p.id AND bi.status != 'Voided') AS last_issue_dt,
            (SELECT GROUP_CONCAT(DISTINCT NULLIF(bi3.report_patient_name, '') ORDER BY bi3.id DESC SEPARATOR ', ') FROM blood_issues bi3 WHERE bi3.patient_id = p.id AND bi3.status != 'Voided') AS report_names_txt,
            (SELECT GROUP_CONCAT(CONCAT(COALESCE(NULLIF(bii.unit_barcode,''),'NoBag'), CASE WHEN bu.barcode IS NOT NULL AND bu.barcode != '' AND bu.barcode != bii.unit_barcode THEN CONCAT(' [Stock: ', bu.barcode, ']') ELSE '' END, ' (', bii.blood_group, ' ', bc.short_code, ')') ORDER BY bii.id DESC SEPARATOR ', ')
             FROM blood_issues bi
             INNER JOIN blood_issue_items bii ON bii.issue_id = bi.id
             INNER JOIN blood_components bc ON bc.id = bii.component_id
             LEFT JOIN blood_units bu ON bu.id = bii.blood_unit_id
             WHERE bi.patient_id = p.id AND bi.status != 'Voided') AS issued_units_txt
     FROM patients p
     LEFT JOIN hospitals h ON h.id = p.hospital_id
     WHERE {$where}
     ORDER BY COALESCE(last_issue_dt, p.created_at) DESC, p.id DESC
     LIMIT 100",
    $params
);

$canForm = has_any_perm(['patients.create', 'patients.edit']);
$openFormPanel = ($editPat !== null);
$page_title = 'Patients List (بلڈ وصول کنندہ مریض)';
$page_subtitle = 'Search patients with their Blood Group, Hospital, Issued Units & Dates';
$breadcrumbs = [['label' => 'Hospital Operations'], ['label' => 'Patients List']];
$page_actions = '<div class="d-flex gap-2 flex-wrap">';
if (has_perm('issues.view')) {
    $page_actions .= '<a href="' . e(url('pages/quick_issue.php')) . '" class="btn btn-sm btn-blood fw-semibold"><i class="bi bi-droplet-half me-1"></i>Patient Issue &amp; Report</a>';
}
if ($canForm) {
    $page_actions .= '<button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#patRegisterPanel"><i class="bi bi-person-plus me-1"></i>Register / Edit Patient</button>';
}
$page_actions .= '</div>';
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="bbms-card p-3 mb-3">
    <form method="get" class="d-flex gap-2 align-items-center flex-wrap">
        <div class="flex-grow-1" style="min-width:250px;">
            <input type="text" name="q" class="form-control form-control-sm" value="<?= e($q) ?>" placeholder="Search Patient by Name, Phone, Hospital, Bag #, Voucher, or Date (DD/MM/YYYY)...">
        </div>
        <?php if ($showAllPatients): ?><input type="hidden" name="show" value="all"><?php endif; ?>
        <button type="submit" class="btn btn-sm btn-blood px-3 fw-semibold"><i class="bi bi-search me-1"></i>Search</button>
        <a href="<?= e(url('pages/patients.php' . ($showAllPatients ? '' : '?show=all'))) ?>" class="btn btn-sm <?= $showAllPatients ? 'btn-dark' : 'btn-outline-secondary' ?>">
            <?= $showAllPatients ? 'Issued Patients Only' : 'Show All Records' ?>
        </a>
        <?php if ($q !== ''): ?>
        <a href="<?= e(url('pages/patients.php')) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
        <?php endif; ?>
        <span class="badge bg-light text-dark border ms-auto"><?= count($patients) ?> Patient(s)</span>
    </form>
</div>

<?php if ($canForm): ?>
<div class="collapse <?= $openFormPanel ? 'show' : '' ?> mb-3" id="patRegisterPanel">
    <div class="bbms-card p-3">
        <h2 class="h6 fw-bold mb-3"><?= $editPat ? 'Edit Patient: ' . e($editPat['patient_code']) : 'Register / Update Patient (ERP Record)' ?></h2>
        <form method="post" class="row g-2">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_patient">
            <input type="hidden" name="patient_id" value="<?= (int)($editPat['id'] ?? 0) ?>">
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1">Patient Full Name *</label>
                <input type="text" name="full_name" class="form-control form-control-sm" required value="<?= e($editPat['full_name'] ?? '') ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">Blood Group *</label>
                <select name="blood_group" class="form-select form-select-sm" required>
                    <option value="">Select</option>
                    <?php foreach ($bloodGroups as $bg): ?>
                    <option value="<?= e($bg) ?>" <?= ($editPat['blood_group'] ?? '') === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">Gender</label>
                <select name="gender" class="form-select form-select-sm">
                    <?php foreach (['Male', 'Female', 'Other'] as $g): ?>
                    <option value="<?= $g ?>" <?= ($editPat['gender'] ?? 'Male') === $g ? 'selected' : '' ?>><?= $g ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-1">
                <label class="form-label small fw-semibold mb-1">Age</label>
                <input type="number" name="age_years" class="form-control form-control-sm" value="<?= e($editPat['age_years'] ?? '') ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">Contact Phone</label>
                <input type="text" name="contact_phone" class="form-control form-control-sm" value="<?= e($editPat['contact_phone'] ?? '') ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Hospital</label>
                <select name="hospital_id" class="form-select form-select-sm">
                    <option value="">-- Walk-in --</option>
                    <?php foreach ($hospitals as $h): ?>
                    <option value="<?= (int)$h['id'] ?>" <?= (int)($editPat['hospital_id'] ?? 0) === (int)$h['id'] ? 'selected' : '' ?>><?= e($h['hospital_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">MR #</label>
                <input type="text" name="mr_number" class="form-control form-control-sm" value="<?= e($editPat['mr_number'] ?? '') ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">Ward / Bed</label>
                <input type="text" name="ward" class="form-control form-control-sm" value="<?= e($editPat['ward'] ?? '') ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">Consultant</label>
                <input type="text" name="consultant_name" class="form-control form-control-sm" value="<?= e($editPat['consultant_name'] ?? '') ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">Status</label>
                <select name="status" class="form-select form-select-sm">
                    <?php foreach (['Active', 'Discharged', 'Deceased'] as $st): ?>
                    <option value="<?= $st ?>" <?= ($editPat['status'] ?? 'Active') === $st ? 'selected' : '' ?>><?= $st ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($canRestricted): ?>
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Diagnosis</label>
                <input type="text" name="diagnosis" class="form-control form-control-sm" value="<?= e($editPat['diagnosis'] ?? '') ?>">
            </div>
            <?php endif; ?>
            <div class="col-md-2 d-flex align-items-end gap-1">
                <button type="submit" class="btn btn-sm btn-blood flex-fill"><?= $editPat ? 'Update' : 'Save Patient' ?></button>
                <?php if ($editPat): ?><a href="<?= e(url('pages/patients.php')) ?>" class="btn btn-sm btn-outline-secondary">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" style="font-size:0.9rem;">
            <thead>
                <tr>
                    <th>Patient ID</th>
                    <th>Patient Name &amp; Contact</th>
                    <th>Group</th>
                    <th>Hospital</th>
                    <th>Issued Products / Date</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($patients)): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">No blood recipient patients found.</td></tr>
            <?php else: foreach ($patients as $p):
                $unitsSummary = trim((string)($p['issued_units_txt'] ?? ''));
            ?>
                <tr>
                    <td><a href="<?= e(url('pages/patients.php?view=' . $p['id'])) ?>" class="fw-bold text-decoration-none"><?= e($p['patient_code']) ?></a></td>
                    <td>
                        <?php
                        $repNames = trim((string)($p['report_names_txt'] ?? ''));
                        $isHospAcct = (($p['diagnosis'] ?? '') === 'Hospital Account');
                        if ($isHospAcct && $repNames !== ''):
                        ?>
                        <div class="fw-semibold"><?= e($repNames) ?></div>
                        <div class="small"><span class="badge bg-primary-subtle text-primary">Party: <?= e($p['full_name']) ?></span></div>
                        <?php else: ?>
                        <div class="fw-semibold"><?= e($p['full_name']) ?></div>
                        <?php if ($repNames !== '' && strcasecmp($repNames, (string)$p['full_name']) !== 0): ?>
                        <div class="text-muted" style="font-size:0.75rem;">Patient(s): <?= e($repNames) ?></div>
                        <?php endif; ?>
                        <?php endif; ?>
                        <div class="text-muted small">
                            <?= e($p['gender']) ?><?= (int)$p['age_years'] > 0 ? ', ' . (int)$p['age_years'] . 'y' : '' ?>
                            <?= !empty($p['contact_phone']) ? ' &bull; ' . e($p['contact_phone']) : '' ?>
                            <?= !empty($p['mr_number']) ? ' &bull; MR: ' . e($p['mr_number']) : '' ?>
                        </div>
                    </td>
                    <td><?= blood_group_badge($p['blood_group']) ?></td>
                    <td><?= e($p['hospital_name'] ?: 'Walk-in') ?></td>
                    <td>
                        <?php if ($unitsSummary !== ''): ?>
                            <div class="fw-semibold text-dark small"><?= e(mb_substr($unitsSummary, 0, 90)) ?><?= mb_strlen($unitsSummary) > 90 ? '...' : '' ?></div>
                            <?php if (!empty($p['last_issue_dt'])): ?>
                            <div class="text-muted" style="font-size:0.76rem;">Last Issue: <?= e(format_datetime($p['last_issue_dt'])) ?> (<?= (int)$p['issue_count'] ?> bill<?= (int)$p['issue_count'] === 1 ? '' : 's' ?>)</div>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="text-muted small">Registered Only (No Blood Issued)</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="d-flex gap-1 flex-wrap">
                            <a href="<?= e(url('pages/patients.php?view=' . $p['id'])) ?>" class="btn btn-sm btn-outline-dark">History</a>
                            <a href="<?= e(url('pages/party_ledger.php?mode=patient&key=' . urlencode(bbms_party_key_from_row((string)$p['full_name'], (string)($p['contact_phone'] ?? ''), 0)))) ?>" class="btn btn-sm btn-outline-danger"><i class="bi bi-journal-text me-1"></i>Patient Khata</a>
                            <?php if (has_perm('issues.view')): ?>
                            <a href="<?= e(url('pages/quick_issue.php?mode=existing&party=' . urlencode('P:' . (int)$p['id']))) ?>" class="btn btn-sm btn-blood">Issue</a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
