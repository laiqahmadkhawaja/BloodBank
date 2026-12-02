<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('hospitals.view');

$hospTypes = ['Government Hospital', 'Private Hospital', 'Clinic', 'Laboratory', 'Emergency / Ambulance', 'Individual Patient', 'Other'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_hospital') {
        $hid = (int)($_POST['hospital_id'] ?? 0);
        require_perm($hid > 0 ? 'hospitals.edit' : 'hospitals.create');

        $name = trim((string)($_POST['hospital_name'] ?? ''));
        $type = trim((string)($_POST['hospital_type'] ?? 'Private Hospital'));
        $address = trim((string)($_POST['address'] ?? ''));
        $city = trim((string)($_POST['city'] ?? ''));
        $contactPerson = trim((string)($_POST['contact_person'] ?? ''));
        $contactPhone = trim((string)($_POST['contact_phone'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $license = trim((string)($_POST['license_number'] ?? ''));
        $billingInfo = trim((string)($_POST['billing_info'] ?? ''));
        $creditLimit = max(0, (float)($_POST['credit_limit'] ?? 0));
        $status = in_array($_POST['status'] ?? '', ['Active', 'Inactive', 'Suspended'], true) ? $_POST['status'] : 'Active';
        $notes = trim((string)($_POST['notes'] ?? ''));

        if ($name === '' || $address === '' || $city === '' || $contactPerson === '' || $contactPhone === '') {
            set_flash('danger', 'Please fill in all required hospital fields.');
            redirect('pages/hospitals.php');
        }

        db_begin();
        try {
            if ($hid > 0) {
                $old = db_fetch_one("SELECT hospital_code, hospital_name FROM hospitals WHERE id = ? AND is_deleted = 0", [$hid], 'i');
                db_exec(
                    "UPDATE hospitals SET hospital_name=?, hospital_type=?, address=?, city=?, contact_person=?, contact_phone=?, email=?, license_number=?, billing_info=?, credit_limit=?, status=?, notes=? WHERE id=?",
                    [$name, $type, $address, $city, $contactPerson, $contactPhone, $email, $license, $billingInfo, $creditLimit, $status, $notes, $hid],
                    'sssssssssdssi'
                );
                audit_log('HOSPITAL_UPDATED', 'hospitals', $hid, $old['hospital_code'] ?? '', null, ['name' => $name, 'status' => $status]);
                set_flash('success', 'Hospital updated.');
            } else {
                $code = next_document_number('hospital');
                $newId = db_insert(
                    "INSERT INTO hospitals (hospital_code, hospital_name, hospital_type, address, city, contact_person, contact_phone, email, license_number, billing_info, credit_limit, status, notes, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [$code, $name, $type, $address, $city, $contactPerson, $contactPhone, $email, $license, $billingInfo, $creditLimit, $status, $notes, (int)current_user()['id']]
                );
                audit_log('HOSPITAL_CREATED', 'hospitals', $newId, $code, null, ['name' => $name, 'city' => $city]);
                set_flash('success', "Hospital {$code} registered.");
            }
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Error saving hospital: ' . $e->getMessage());
        }
        redirect('pages/hospitals.php');
    } elseif ($action === 'soft_delete') {
        require_perm('hospitals.delete');
        $hid = (int)($_POST['hospital_id'] ?? 0);
        $h = db_fetch_one("SELECT hospital_code FROM hospitals WHERE id = ?", [$hid], 'i');
        if ($h) {
            db_exec("UPDATE hospitals SET is_deleted = 1, deleted_at = NOW(), deleted_by = ? WHERE id = ?", [(int)current_user()['id'], $hid], 'ii');
            audit_log('HOSPITAL_SOFT_DELETED', 'hospitals', $hid, $h['hospital_code']);
            set_flash('success', 'Hospital removed.');
        }
        redirect('pages/hospitals.php');
    }
}

$viewId = (int)($_GET['view'] ?? 0);
if ($viewId > 0) {
    $hosp = db_fetch_one("SELECT * FROM hospitals WHERE id = ? AND is_deleted = 0", [$viewId], 'i');
    if (!$hosp) {
        set_flash('danger', 'Hospital not found.');
        redirect('pages/hospitals.php');
    }
    $outstanding = (float)db_fetch_val("SELECT COALESCE(SUM(balance_amount), 0) FROM invoices WHERE hospital_id = ? AND is_deleted = 0 AND status NOT IN ('Voided','Paid')", [$viewId], 'i');
    $reqs = db_fetch_all("SELECT br.*, p.full_name AS patient_name, bc.short_code FROM blood_requests br INNER JOIN patients p ON p.id = br.patient_id INNER JOIN blood_components bc ON bc.id = br.component_id WHERE br.hospital_id = ? AND br.is_deleted = 0 ORDER BY br.id DESC LIMIT 20", [$viewId], 'i');

    $page_title = 'Hospital: ' . $hosp['hospital_name'];
    $breadcrumbs = [['label' => 'Hospitals', 'url' => url('pages/hospitals.php')], ['label' => $hosp['hospital_code']]];
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="row g-3">
        <div class="col-lg-5">
            <div class="bbms-card p-3">
                <div class="d-flex justify-content-between mb-2">
                    <span class="fw-bold"><?= e($hosp['hospital_code']) ?></span>
                    <?= status_badge($hosp['status']) ?>
                </div>
                <dl class="row small mb-0">
                    <dt class="col-5 text-muted">Type</dt><dd class="col-7"><?= e($hosp['hospital_type']) ?></dd>
                    <dt class="col-5 text-muted">City / Address</dt><dd class="col-7"><?= e($hosp['city']) ?> &mdash; <?= e($hosp['address']) ?></dd>
                    <dt class="col-5 text-muted">Contact Person</dt><dd class="col-7"><?= e($hosp['contact_person']) ?> (<?= e($hosp['contact_phone']) ?>)</dd>
                    <dt class="col-5 text-muted">Email</dt><dd class="col-7"><?= e($hosp['email'] ?: '—') ?></dd>
                    <dt class="col-5 text-muted">License #</dt><dd class="col-7"><?= e($hosp['license_number'] ?: '—') ?></dd>
                    <dt class="col-5 text-muted">Credit Limit</dt><dd class="col-7"><?= format_money($hosp['credit_limit']) ?></dd>
                    <dt class="col-5 text-muted">Outstanding Balance</dt><dd class="col-7 fw-bold text-danger"><?= format_money($outstanding) ?></dd>
                </dl>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="bbms-card p-3">
                <h2 class="h6 fw-bold mb-2">Recent Blood Requests</h2>
                <div class="table-responsive">
                    <table class="table table-sm small mb-0">
                        <thead><tr><th>Request #</th><th>Patient</th><th>Blood &amp; Comp</th><th>Qty</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php if (empty($reqs)): ?>
                            <tr><td colspan="5" class="text-center text-muted py-3">No blood requests yet.</td></tr>
                        <?php else: foreach ($reqs as $r): ?>
                            <tr>
                                <td><a href="<?= e(url('pages/requests.php?view=' . $r['id'])) ?>"><?= e($r['request_code']) ?></a></td>
                                <td><?= e($r['patient_name']) ?></td>
                                <td><?= blood_group_badge($r['blood_group']) ?> <?= e($r['short_code']) ?></td>
                                <td><?= (int)$r['units_fulfilled'] ?>/<?= (int)$r['units_requested'] ?></td>
                                <td><?= status_badge($r['status']) ?></td>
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

$editHosp = isset($_GET['edit']) ? db_fetch_one("SELECT * FROM hospitals WHERE id = ? AND is_deleted = 0", [(int)$_GET['edit']], 'i') : null;
$q = trim((string)($_GET['q'] ?? ''));
$where = "h.is_deleted = 0" . ($q !== '' ? " AND (h.hospital_code LIKE ? OR h.hospital_name LIKE ? OR h.city LIKE ?)" : "");
$params = $q !== '' ? ['%' . $q . '%', '%' . $q . '%', '%' . $q . '%'] : [];
$hospitals = db_fetch_all(
    "SELECT h.*, COALESCE((SELECT SUM(i.balance_amount) FROM invoices i WHERE i.hospital_id = h.id AND i.is_deleted = 0 AND i.status NOT IN ('Voided','Paid')), 0) AS balance_due
     FROM hospitals h WHERE {$where} ORDER BY h.id DESC",
    $params
);

$page_title = 'Hospitals & Partner Institutions';
$page_subtitle = 'Registered hospitals, clinics, laboratories, and account balances';
$breadcrumbs = [['label' => 'Hospital Operations'], ['label' => 'Hospitals']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <?php if (has_any_perm(['hospitals.create', 'hospitals.edit'])): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3"><?= $editHosp ? 'Edit Hospital: ' . e($editHosp['hospital_code']) : 'Register Hospital / Institution' ?></h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_hospital">
                <input type="hidden" name="hospital_id" value="<?= (int)($editHosp['id'] ?? 0) ?>">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Hospital / Organization Name *</label>
                    <input type="text" name="hospital_name" class="form-control form-control-sm" required value="<?= e($editHosp['hospital_name'] ?? '') ?>">
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Institution Type *</label>
                        <select name="hospital_type" class="form-select form-select-sm">
                            <?php foreach ($hospTypes as $ht): ?>
                            <option value="<?= e($ht) ?>" <?= ($editHosp['hospital_type'] ?? '') === $ht ? 'selected' : '' ?>><?= e($ht) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">City *</label>
                        <input type="text" name="city" class="form-control form-control-sm" required value="<?= e($editHosp['city'] ?? '') ?>">
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Address *</label>
                    <input type="text" name="address" class="form-control form-control-sm" required value="<?= e($editHosp['address'] ?? '') ?>">
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Contact Person *</label>
                        <input type="text" name="contact_person" class="form-control form-control-sm" required value="<?= e($editHosp['contact_person'] ?? '') ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Contact Phone *</label>
                        <input type="text" name="contact_phone" class="form-control form-control-sm" required value="<?= e($editHosp['contact_phone'] ?? '') ?>">
                    </div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Email</label>
                        <input type="email" name="email" class="form-control form-control-sm" value="<?= e($editHosp['email'] ?? '') ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">License / Reg #</label>
                        <input type="text" name="license_number" class="form-control form-control-sm" value="<?= e($editHosp['license_number'] ?? '') ?>">
                    </div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Credit Limit</label>
                        <input type="number" step="0.01" name="credit_limit" class="form-control form-control-sm" value="<?= e($editHosp['credit_limit'] ?? '0') ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Status</label>
                        <select name="status" class="form-select form-select-sm">
                            <?php foreach (['Active', 'Inactive', 'Suspended'] as $st): ?>
                            <option value="<?= $st ?>" <?= ($editHosp['status'] ?? 'Active') === $st ? 'selected' : '' ?>><?= $st ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Billing Info / Notes</label>
                    <input type="text" name="billing_info" class="form-control form-control-sm" value="<?= e($editHosp['billing_info'] ?? '') ?>">
                </div>
                <div class="d-flex gap-2 mt-3">
                    <button type="submit" class="btn btn-sm btn-blood flex-fill"><?= $editHosp ? 'Update Hospital' : 'Save Hospital' ?></button>
                    <?php if ($editHosp): ?><a href="<?= e(url('pages/hospitals.php')) ?>" class="btn btn-sm btn-outline-secondary">Cancel</a><?php endif; ?>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="col-lg-<?= has_any_perm(['hospitals.create', 'hospitals.edit']) ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header">
                <span>Registered Institutions (<?= count($hospitals) ?>)</span>
                <form method="get" class="d-flex gap-1">
                    <input type="text" name="q" class="form-control form-control-sm" value="<?= e($q) ?>" placeholder="Search hospitals...">
                    <button class="btn btn-sm btn-outline-secondary">Find</button>
                </form>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead><tr><th>ID</th><th>Institution</th><th>Contact</th><th>Balance Due</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php if (empty($hospitals)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No hospitals registered yet.</td></tr>
                    <?php else: foreach ($hospitals as $h): ?>
                        <tr>
                            <td><a href="<?= e(url('pages/hospitals.php?view=' . $h['id'])) ?>" class="fw-bold text-decoration-none"><?= e($h['hospital_code']) ?></a></td>
                            <td>
                                <div class="fw-semibold"><?= e($h['hospital_name']) ?></div>
                                <div class="text-muted"><?= e($h['hospital_type']) ?> &bull; <?= e($h['city']) ?></div>
                            </td>
                            <td><?= e($h['contact_person']) ?><br><span class="text-muted"><?= e($h['contact_phone']) ?></span></td>
                            <td class="fw-semibold <?= $h['balance_due'] > 0 ? 'text-danger' : '' ?>"><?= format_money($h['balance_due']) ?></td>
                            <td><?= status_badge($h['status']) ?></td>
                            <td>
                                <div class="d-flex gap-1">
                                    <a href="<?= e(url('pages/hospitals.php?view=' . $h['id'])) ?>" class="btn btn-sm btn-outline-dark">View</a>
                                    <?php if (has_perm('hospitals.edit')): ?>
                                    <a href="<?= e(url('pages/hospitals.php?edit=' . $h['id'])) ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                                    <?php endif; ?>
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
