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
    $issues = db_fetch_all("SELECT bi.*, bii.unit_barcode, bii.blood_group, bc.short_code FROM blood_issues bi INNER JOIN blood_issue_items bii ON bii.issue_id = bi.id INNER JOIN blood_components bc ON bc.id = bii.component_id WHERE bi.patient_id = ? ORDER BY bi.id DESC", [$viewId], 'i');

    $page_title = 'Patient: ' . $pat['patient_code'];
    $breadcrumbs = [['label' => 'Patients', 'url' => url('pages/patients.php')], ['label' => $pat['patient_code']]];
    $page_actions = has_perm('requests.create') ? '<a href="' . e(url('pages/requests.php?action=new&patient_id=' . $viewId)) . '" class="btn btn-sm btn-blood"><i class="bi bi-plus-circle me-1"></i>New Blood Request</a>' : '';
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="row g-3">
        <div class="col-lg-5">
            <div class="bbms-card p-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h2 class="h6 fw-bold mb-0"><?= e($pat['full_name']) ?></h2>
                    <?= blood_group_badge($pat['blood_group']) ?>
                </div>
                <dl class="row small mb-0">
                    <dt class="col-5 text-muted">Patient ID</dt><dd class="col-7 fw-bold"><?= e($pat['patient_code']) ?></dd>
                    <dt class="col-5 text-muted">MR Number</dt><dd class="col-7"><?= e($pat['mr_number'] ?: '—') ?></dd>
                    <dt class="col-5 text-muted">Gender / Age</dt><dd class="col-7"><?= e($pat['gender']) ?> &bull; <?= (int)$pat['age_years'] ?> yrs</dd>
                    <dt class="col-5 text-muted">Hospital</dt><dd class="col-7"><?= e($pat['hospital_name'] ?: '—') ?></dd>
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
                        <thead><tr><th>Issue #</th><th>Unit Barcode</th><th>Component</th><th>Date</th></tr></thead>
                        <tbody>
                        <?php if (empty($issues)): ?>
                            <tr><td colspan="4" class="text-muted text-center py-2">No units issued yet.</td></tr>
                        <?php else: foreach ($issues as $is): ?>
                            <tr>
                                <td><a href="<?= e(url('pages/issues.php?voucher=' . $is['id'])) ?>"><?= e($is['issue_code']) ?></a></td>
                                <td><code><?= e($is['unit_barcode']) ?></code></td>
                                <td><?= blood_group_badge($is['blood_group']) ?> <?= e($is['short_code']) ?></td>
                                <td><?= format_datetime($is['issue_datetime']) ?></td>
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
$where = "p.is_deleted = 0" . ($q !== '' ? " AND (p.patient_code LIKE ? OR p.full_name LIKE ? OR p.mr_number LIKE ?)" : "");
$params = $q !== '' ? ['%' . $q . '%', '%' . $q . '%', '%' . $q . '%'] : [];
$patients = db_fetch_all(
    "SELECT p.*, h.hospital_name FROM patients p LEFT JOIN hospitals h ON h.id = p.hospital_id WHERE {$where} ORDER BY p.id DESC LIMIT 60",
    $params
);

$page_title = 'Patient Management';
$page_subtitle = 'Register patients requiring blood components and track cross-match & transfusion history';
$breadcrumbs = [['label' => 'Hospital Operations'], ['label' => 'Patients']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <?php if (has_any_perm(['patients.create', 'patients.edit'])): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3"><?= $editPat ? 'Edit Patient: ' . e($editPat['patient_code']) : 'Register Patient' ?></h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_patient">
                <input type="hidden" name="patient_id" value="<?= (int)($editPat['id'] ?? 0) ?>">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Patient Full Name *</label>
                    <input type="text" name="full_name" class="form-control form-control-sm" required value="<?= e($editPat['full_name'] ?? '') ?>">
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">MR / Hospital Reg #</label>
                        <input type="text" name="mr_number" class="form-control form-control-sm" value="<?= e($editPat['mr_number'] ?? '') ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Blood Group *</label>
                        <select name="blood_group" class="form-select form-select-sm" required>
                            <option value="">Select</option>
                            <?php foreach ($bloodGroups as $bg): ?>
                            <option value="<?= e($bg) ?>" <?= ($editPat['blood_group'] ?? '') === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-4">
                        <label class="form-label small fw-semibold">Gender</label>
                        <select name="gender" class="form-select form-select-sm">
                            <?php foreach (['Male', 'Female', 'Other'] as $g): ?>
                            <option value="<?= $g ?>" <?= ($editPat['gender'] ?? 'Male') === $g ? 'selected' : '' ?>><?= $g ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-5">
                        <label class="form-label small fw-semibold">DOB</label>
                        <input type="date" name="dob" class="form-control form-control-sm" value="<?= e($editPat['dob'] ?? '') ?>">
                    </div>
                    <div class="col-3">
                        <label class="form-label small fw-semibold">Age</label>
                        <input type="number" name="age_years" class="form-control form-control-sm" value="<?= e($editPat['age_years'] ?? '') ?>">
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Hospital</label>
                    <select name="hospital_id" class="form-select form-select-sm">
                        <option value="">-- Individual / Walk-in --</option>
                        <?php foreach ($hospitals as $h): ?>
                        <option value="<?= (int)$h['id'] ?>" <?= (int)($editPat['hospital_id'] ?? 0) === (int)$h['id'] ? 'selected' : '' ?>><?= e($h['hospital_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6"><label class="form-label small fw-semibold">Ward</label><input type="text" name="ward" class="form-control form-control-sm" value="<?= e($editPat['ward'] ?? '') ?>"></div>
                    <div class="col-6"><label class="form-label small fw-semibold">Bed #</label><input type="text" name="bed_number" class="form-control form-control-sm" value="<?= e($editPat['bed_number'] ?? '') ?>"></div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6"><label class="form-label small fw-semibold">Consultant</label><input type="text" name="consultant_name" class="form-control form-control-sm" value="<?= e($editPat['consultant_name'] ?? '') ?>"></div>
                    <div class="col-6"><label class="form-label small fw-semibold">Contact Phone</label><input type="text" name="contact_phone" class="form-control form-control-sm" value="<?= e($editPat['contact_phone'] ?? '') ?>"></div>
                </div>
                <?php if ($canRestricted): ?>
                <div class="mb-2">
                    <label class="form-label small fw-semibold text-danger">Clinical Diagnosis / Indication (Restricted)</label>
                    <textarea name="diagnosis" class="form-control form-control-sm" rows="2"><?= e($editPat['diagnosis'] ?? '') ?></textarea>
                </div>
                <?php endif; ?>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Status</label>
                    <select name="status" class="form-select form-select-sm">
                        <?php foreach (['Active', 'Discharged', 'Deceased'] as $st): ?>
                        <option value="<?= $st ?>" <?= ($editPat['status'] ?? 'Active') === $st ? 'selected' : '' ?>><?= $st ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-sm btn-blood flex-fill"><?= $editPat ? 'Update Patient' : 'Register Patient' ?></button>
                    <?php if ($editPat): ?><a href="<?= e(url('pages/patients.php')) ?>" class="btn btn-sm btn-outline-secondary">Cancel</a><?php endif; ?>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="col-lg-<?= has_any_perm(['patients.create', 'patients.edit']) ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header">
                <span>Patients List</span>
                <form method="get" class="d-flex gap-1">
                    <input type="text" name="q" class="form-control form-control-sm" value="<?= e($q) ?>" placeholder="Name, PAT#, MR#...">
                    <button class="btn btn-sm btn-outline-secondary">Search</button>
                </form>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead><tr><th>Patient ID</th><th>Name &amp; MR#</th><th>Group</th><th>Hospital / Ward</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php if (empty($patients)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No patients registered yet.</td></tr>
                    <?php else: foreach ($patients as $p): ?>
                        <tr>
                            <td><a href="<?= e(url('pages/patients.php?view=' . $p['id'])) ?>" class="fw-bold text-decoration-none"><?= e($p['patient_code']) ?></a></td>
                            <td>
                                <div class="fw-semibold"><?= e($p['full_name']) ?></div>
                                <div class="text-muted">MR: <?= e($p['mr_number'] ?: '—') ?> &bull; <?= e($p['gender']) ?>, <?= (int)$p['age_years'] ?>y</div>
                            </td>
                            <td><?= blood_group_badge($p['blood_group']) ?></td>
                            <td><?= e($p['hospital_name'] ?: 'Walk-in') ?><br><span class="text-muted"><?= e($p['ward'] ?: '') ?></span></td>
                            <td><?= status_badge($p['status']) ?></td>
                            <td>
                                <div class="d-flex gap-1">
                                    <a href="<?= e(url('pages/patients.php?view=' . $p['id'])) ?>" class="btn btn-sm btn-outline-dark">View</a>
                                    <?php if (has_perm('patients.edit')): ?><a href="<?= e(url('pages/patients.php?edit=' . $p['id'])) ?>" class="btn btn-sm btn-outline-primary">Edit</a><?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
