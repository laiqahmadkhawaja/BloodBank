<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('donors.view');

$cnicRequired = (bool)setting('cnic_required', false);
$bloodGroups = get_blood_groups();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_donor') {
        $donorId = (int)($_POST['donor_id'] ?? 0);
        require_perm($donorId > 0 ? 'donors.edit' : 'donors.create');

        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $fatherName = trim((string)($_POST['father_husband_name'] ?? ''));
        $gender = trim((string)($_POST['gender'] ?? 'Male'));
        $dob = trim((string)($_POST['dob'] ?? ''));
        $ageInput = (int)($_POST['age_years'] ?? 0);
        if ($dob === '' && $ageInput >= 18 && $ageInput <= 75) {
            $dob = date('Y-m-d', strtotime("-{$ageInput} years"));
        }
        $cnic = trim((string)($_POST['cnic'] ?? ''));
        $mobile = trim((string)($_POST['mobile'] ?? ''));
        $altMobile = trim((string)($_POST['alt_mobile'] ?? ''));
        $city = trim((string)($_POST['city'] ?? ''));
        $address = trim((string)($_POST['address'] ?? ''));
        if ($address === '' && $city !== '') {
            $address = $city;
        }
        $area = trim((string)($_POST['area'] ?? ''));
        $bloodGroup = trim((string)($_POST['blood_group'] ?? ''));
        $donorType = trim((string)($_POST['donor_type'] ?? 'Voluntary'));
        $emergName = trim((string)($_POST['emergency_contact_name'] ?? ''));
        $emergPhone = trim((string)($_POST['emergency_contact_phone'] ?? ''));
        $consentSigned = isset($_POST['consent_signed']) ? 1 : 0;
        $contactPerm = isset($_POST['contact_permission']) ? 1 : 0;
        $whatsappOpt = isset($_POST['whatsapp_opt_in']) ? 1 : 0;
        $notes = trim((string)($_POST['notes'] ?? ''));
        $medicalNotes = has_perm('donors.view_restricted') ? trim((string)($_POST['medical_notes'] ?? '')) : null;

        if ($fullName === '' || $dob === '' || $mobile === '' || $city === '' || !in_array($bloodGroup, $bloodGroups, true)) {
            set_flash('danger', 'Please complete Name, Age/DOB, Mobile, City, and Blood Group.');
            redirect('pages/donors.php' . ($donorId > 0 ? '?action=edit&id=' . $donorId : '?action=new'));
        }
        if ($cnicRequired && $cnic === '') {
            set_flash('danger', 'CNIC is required by blood bank policy.');
            redirect('pages/donors.php' . ($donorId > 0 ? '?action=edit&id=' . $donorId : '?action=new'));
        }
        if (!$consentSigned) {
            set_flash('danger', 'Donation registration consent must be recorded before saving.');
            redirect('pages/donors.php' . ($donorId > 0 ? '?action=edit&id=' . $donorId : '?action=new'));
        }

        // Duplicate donor detection (mobile or CNIC)
        $dupMobile = db_fetch_one("SELECT id, donor_code, full_name FROM donors WHERE is_deleted = 0 AND mobile = ? AND id != ?", [$mobile, $donorId], 'si');
        if ($dupMobile) {
            set_flash('danger', "Duplicate donor detected: Mobile {$mobile} is already registered under {$dupMobile['donor_code']} ({$dupMobile['full_name']}).");
            redirect('pages/donors.php' . ($donorId > 0 ? '?action=edit&id=' . $donorId : '?action=new'));
        }
        if ($cnic !== '') {
            $dupCnic = db_fetch_one("SELECT id, donor_code, full_name FROM donors WHERE is_deleted = 0 AND cnic = ? AND id != ?", [$cnic, $donorId], 'si');
            if ($dupCnic) {
                set_flash('danger', "Duplicate donor detected: CNIC {$cnic} is already registered under {$dupCnic['donor_code']} ({$dupCnic['full_name']}).");
                redirect('pages/donors.php' . ($donorId > 0 ? '?action=edit&id=' . $donorId : '?action=new'));
            }
        }

        db_begin();
        try {
            if ($donorId > 0) {
                $old = db_fetch_one("SELECT * FROM donors WHERE id = ? AND is_deleted = 0", [$donorId], 'i');
                if (!$old) {
                    throw new RuntimeException('Donor not found.');
                }
                $medSave = $medicalNotes !== null ? $medicalNotes : $old['medical_notes'];
                db_exec(
                    "UPDATE donors SET full_name=?, father_husband_name=?, gender=?, dob=?, cnic=?, mobile=?, alt_mobile=?, address=?, city=?, area=?, blood_group=?, donor_type=?, emergency_contact_name=?, emergency_contact_phone=?, consent_signed=?, consent_date=IF(consent_date IS NULL AND ?=1, NOW(), consent_date), contact_permission=?, whatsapp_opt_in=?, medical_notes=?, notes=? WHERE id=?",
                    [$fullName, $fatherName, $gender, $dob, ($cnic !== '' ? $cnic : null), $mobile, $altMobile, $address, $city, $area, $bloodGroup, $donorType, $emergName, $emergPhone, $consentSigned, $consentSigned, $contactPerm, $whatsappOpt, $medSave, $notes, $donorId],
                    'ssssssssssssssiiiissi'
                );
                audit_log('DONOR_UPDATED', 'donors', $donorId, $old['donor_code'], ['full_name' => $old['full_name'], 'mobile' => $old['mobile'], 'blood_group' => $old['blood_group']], ['full_name' => $fullName, 'mobile' => $mobile, 'blood_group' => $bloodGroup]);
                db_commit();
                set_flash('success', "Donor {$old['donor_code']} updated.");
                redirect('pages/donors.php?view=' . $donorId);
            } else {
                $donorCode = next_document_number('donor');
                $newId = db_insert(
                    "INSERT INTO donors (donor_code, full_name, father_husband_name, gender, dob, cnic, mobile, alt_mobile, address, city, area, blood_group, donor_type, registration_date, status, contact_permission, whatsapp_opt_in, emergency_contact_name, emergency_contact_phone, consent_signed, consent_date, medical_notes, notes, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), 'Active', ?, ?, ?, ?, ?, NOW(), ?, ?, ?)",
                    [$donorCode, $fullName, $fatherName, $gender, $dob, ($cnic !== '' ? $cnic : null), $mobile, $altMobile, $address, $city, $area, $bloodGroup, $donorType, $contactPerm, $whatsappOpt, $emergName, $emergPhone, $consentSigned, $medicalNotes, $notes, (int)current_user()['id']]
                );
                audit_log('DONOR_CREATED', 'donors', $newId, $donorCode, null, ['full_name' => $fullName, 'blood_group' => $bloodGroup, 'city' => $city]);
                db_commit();
                set_flash('success', "Donor registered with ID {$donorCode}.");
                redirect('pages/donors.php?view=' . $newId);
            }
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', $e->getMessage());
            redirect('pages/donors.php');
        }
    } elseif ($action === 'soft_delete_donor') {
        require_perm('donors.delete');
        $id = (int)($_POST['donor_id'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? 'Soft deleted by authorized staff'));
        $d = db_fetch_one("SELECT donor_code FROM donors WHERE id = ? AND is_deleted = 0", [$id], 'i');
        if ($d) {
            db_exec("UPDATE donors SET is_deleted = 1, deleted_at = NOW(), deleted_by = ? WHERE id = ?", [(int)current_user()['id'], $id], 'ii');
            audit_log('DONOR_SOFT_DELETED', 'donors', $id, $d['donor_code'], null, null, $reason);
            set_flash('success', "Donor {$d['donor_code']} removed from active list.");
        }
        redirect('pages/donors.php');
    }
}

$viewId = (int)($_GET['view'] ?? 0);
$actionMode = $_GET['action'] ?? '';
$editId = (int)($_GET['id'] ?? 0);

// Dedicated Donor Profile View
if ($viewId > 0) {
    $donor = db_fetch_one("SELECT * FROM donors WHERE id = ? AND is_deleted = 0", [$viewId], 'i');
    if (!$donor) {
        set_flash('danger', 'Donor not found.');
        redirect('pages/donors.php');
    }
    $screenings = db_fetch_all(
        "SELECT ds.*, u.full_name AS officer_name, ap.full_name AS approver_name
         FROM donor_screenings ds
         LEFT JOIN users u ON u.id = ds.medical_officer_id
         LEFT JOIN users ap ON ap.id = ds.approved_by
         WHERE ds.donor_id = ? ORDER BY ds.screening_date DESC",
        [$viewId], 'i'
    );
    $donations = db_fetch_all(
        "SELECT d.*, bu.id AS unit_id, bu.unit_code, bu.barcode, bu.confirmed_blood_group, bu.group_status, bu.testing_status, bu.inventory_status
         FROM donations d
         LEFT JOIN blood_units bu ON bu.donation_id = d.id AND bu.is_component = 0 AND bu.is_deleted = 0
         WHERE d.donor_id = ? AND d.is_deleted = 0 ORDER BY d.donation_date DESC, d.id DESC",
        [$viewId], 'i'
    );
    $deferrals = db_fetch_all("SELECT dd.*, u.full_name AS officer_name FROM donor_deferrals dd LEFT JOIN users u ON u.id = dd.medical_officer_id WHERE dd.donor_id = ? ORDER BY dd.deferral_date DESC", [$viewId], 'i');
    $contacts = db_fetch_all("SELECT ecl.*, u.full_name AS staff_name FROM emergency_contact_logs ecl LEFT JOIN users u ON u.id = ecl.contacted_by WHERE ecl.donor_id = ? ORDER BY ecl.contacted_at DESC", [$viewId], 'i');

    $page_title = 'Donor Profile: ' . $donor['donor_code'];
    $page_subtitle = $donor['full_name'] . ' — Registered ' . format_date($donor['registration_date']);
    $breadcrumbs = [['label' => 'Donors', 'url' => url('pages/donors.php')], ['label' => $donor['donor_code']]];
    $page_actions = '';
    if (has_perm('donor_screening.create')) {
        $page_actions .= '<a href="' . e(url('pages/donor_screening.php?donor_id=' . $viewId)) . '" class="btn btn-sm btn-outline-primary"><i class="bi bi-clipboard2-pulse me-1"></i>Screen Donor</a>';
    }
    if (has_perm('donations.create')) {
        $page_actions .= '<a href="' . e(url('pages/donations.php?action=new&donor_id=' . $viewId)) . '" class="btn btn-sm btn-blood"><i class="bi bi-heart-pulse me-1"></i>Register Donation</a>';
    }
    if (has_perm('donors.edit')) {
        $page_actions .= '<a href="' . e(url('pages/donors.php?action=edit&id=' . $viewId)) . '" class="btn btn-sm btn-outline-secondary"><i class="bi bi-pencil me-1"></i>Edit</a>';
    }
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="row g-3">
        <div class="col-lg-5">
            <div class="bbms-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div>
                        <span class="text-muted small">Donor ID</span>
                        <h2 class="h5 fw-bold mb-0"><?= e($donor['donor_code']) ?></h2>
                    </div>
                    <div class="text-end">
                        <?= blood_group_badge($donor['blood_group']) ?>
                        <div class="mt-1"><?= status_badge($donor['status']) ?></div>
                    </div>
                </div>
                <dl class="row small mb-0">
                    <dt class="col-5 text-muted">Full Name</dt><dd class="col-7 fw-semibold"><?= e($donor['full_name']) ?></dd>
                    <dt class="col-5 text-muted">Father / Husband</dt><dd class="col-7"><?= e($donor['father_husband_name'] ?: '—') ?></dd>
                    <dt class="col-5 text-muted">Gender / Age</dt><dd class="col-7"><?= e($donor['gender']) ?> &bull; <?= (int)calculate_age($donor['dob']) ?> yrs (DOB: <?= format_date($donor['dob']) ?>)</dd>
                    <dt class="col-5 text-muted">CNIC</dt><dd class="col-7"><?= e($donor['cnic'] ?: '—') ?></dd>
                    <dt class="col-5 text-muted">Mobile</dt><dd class="col-7 fw-semibold"><?= e($donor['mobile']) ?> <?= $donor['alt_mobile'] ? ' / ' . e($donor['alt_mobile']) : '' ?></dd>
                    <dt class="col-5 text-muted">City / Area</dt><dd class="col-7"><?= e($donor['city']) ?><?= $donor['area'] ? ' (' . e($donor['area']) . ')' : '' ?></dd>
                    <dt class="col-5 text-muted">Address</dt><dd class="col-7"><?= e($donor['address']) ?></dd>
                    <dt class="col-5 text-muted">Donor Type</dt><dd class="col-7"><?= e($donor['donor_type']) ?></dd>
                    <dt class="col-5 text-muted">Group Confirmed</dt><dd class="col-7"><?= $donor['blood_group_confirmed'] ? '<span class="text-success fw-semibold">Yes (Lab Confirmed)</span>' : '<span class="text-warning">Unconfirmed</span>' ?></dd>
                    <dt class="col-5 text-muted">Total Donations</dt><dd class="col-7 fw-bold"><?= (int)$donor['total_donations'] ?></dd>
                    <dt class="col-5 text-muted">Last Donation</dt><dd class="col-7"><?= format_date($donor['last_donation_date']) ?></dd>
                    <dt class="col-5 text-muted">Next Eligible</dt><dd class="col-7 fw-semibold text-primary"><?= format_date($donor['next_eligible_date']) ?></dd>
                    <dt class="col-5 text-muted">Emergency Contact</dt><dd class="col-7"><?= e($donor['emergency_contact_name'] ?: '—') ?> <?= e($donor['emergency_contact_phone'] ?: '') ?></dd>
                    <dt class="col-5 text-muted">Consent / Contact</dt><dd class="col-7"><?= $donor['consent_signed'] ? 'Signed' : 'Pending' ?> &bull; Contact: <?= $donor['contact_permission'] ? 'Allowed' : 'No' ?></dd>
                    <dt class="col-5 text-muted">Notes</dt><dd class="col-7"><?= e($donor['notes'] ?: '—') ?></dd>
                    <?php if (has_perm('donors.view_restricted')): ?>
                    <dt class="col-5 text-danger">Medical Notes (Restricted)</dt><dd class="col-7 text-danger"><?= e($donor['medical_notes'] ?: 'None recorded') ?></dd>
                    <?php endif; ?>
                </dl>
            </div>

            <div class="bbms-card p-3">
                <h3 class="h6 fw-bold mb-2">Donor QR / ID Label</h3>
                <div class="d-flex align-items-center gap-3">
                    <div data-qrcode="<?= e($donor['donor_code']) ?>" data-qr-cell="2"></div>
                    <div data-barcode="<?= e($donor['donor_code']) ?>" data-barcode-height="38"></div>
                </div>
            </div>
        </div>

        <div class="col-lg-7">
            <div class="bbms-card p-3 mb-3">
                <h3 class="h6 fw-bold mb-2">Donation &amp; Collection History</h3>
                <div class="table-responsive">
                    <table class="table table-sm align-middle small mb-0">
                        <thead><tr><th>Donation #</th><th>Date</th><th>Type</th><th>Bag / Barcode</th><th>Lab Group</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php if (empty($donations)): ?>
                            <tr><td colspan="6" class="text-muted text-center py-3">No donations recorded yet.</td></tr>
                        <?php else: foreach ($donations as $dn): ?>
                            <tr>
                                <td><a href="<?= e(url('pages/donations.php?view=' . $dn['id'])) ?>" class="fw-semibold text-decoration-none"><?= e($dn['donation_code']) ?></a></td>
                                <td><?= format_date($dn['donation_date']) ?></td>
                                <td><?= e($dn['donation_type']) ?></td>
                                <td><?= $dn['barcode'] ? '<a href="' . e(url('pages/inventory.php?view=' . $dn['unit_id'])) . '"><code>' . e($dn['barcode']) . '</code></a>' : '—' ?></td>
                                <td><?= $dn['confirmed_blood_group'] ? blood_group_badge($dn['confirmed_blood_group']) : e($dn['group_status'] ?: '—') ?></td>
                                <td><?= status_badge($dn['inventory_status'] ?: $dn['status']) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="bbms-card p-3 mb-3">
                <h3 class="h6 fw-bold mb-2">Eligibility Screenings &amp; Deferrals</h3>
                <div class="table-responsive">
                    <table class="table table-sm align-middle small mb-0">
                        <thead><tr><th>Date</th><th>Vitals (BP / Hb / Wt)</th><th>Decision</th><th>Approved By</th></tr></thead>
                        <tbody>
                        <?php if (empty($screenings)): ?>
                            <tr><td colspan="4" class="text-muted text-center py-3">No screening records.</td></tr>
                        <?php else: foreach ($screenings as $sc): ?>
                            <tr>
                                <td><?= format_datetime($sc['screening_date']) ?></td>
                                <td><?= e($sc['bp_systolic'] . '/' . $sc['bp_diastolic']) ?> mmHg &bull; Hb <?= e($sc['hemoglobin_gdl']) ?> &bull; <?= e($sc['weight_kg']) ?> kg</td>
                                <td><?= status_badge($sc['eligibility_status']) ?><?= $sc['deferral_reason_text'] ? '<div class="text-muted">' . e($sc['deferral_reason_text']) . '</div>' : '' ?></td>
                                <td><?= e($sc['approver_name'] ?: 'Pending') ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (!empty($deferrals)): ?>
                <hr>
                <div class="small fw-semibold mb-1">Deferral Log</div>
                <?php foreach ($deferrals as $df): ?>
                    <div class="small border-bottom py-1">
                        <?= status_badge($df['deferral_type']) ?> <strong><?= e($df['reason_text']) ?></strong> &mdash; <?= format_date($df['deferral_date']) ?>
                        <?= $df['expected_return_date'] ? '(Return: ' . format_date($df['expected_return_date']) . ')' : '' ?>
                    </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="bbms-card p-3">
                <h3 class="h6 fw-bold mb-2">Emergency &amp; Follow-up Contact History</h3>
                <?php if (empty($contacts)): ?>
                    <p class="text-muted small mb-0">No emergency donor contact logs recorded.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm small mb-0">
                            <thead><tr><th>Date</th><th>Channel</th><th>Status</th><th>Staff</th><th>Notes</th></tr></thead>
                            <tbody>
                            <?php foreach ($contacts as $ct): ?>
                                <tr>
                                    <td><?= format_datetime($ct['contacted_at']) ?></td>
                                    <td><?= e($ct['contact_channel']) ?></td>
                                    <td><?= status_badge($ct['contact_status']) ?></td>
                                    <td><?= e($ct['staff_name']) ?></td>
                                    <td><?= e($ct['response_notes'] ?: '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

// Create / Edit Dedicated Form Page
if ($actionMode === 'new' || ($actionMode === 'edit' && $editId > 0)) {
    require_perm($actionMode === 'edit' ? 'donors.edit' : 'donors.create');
    $editDonor = $editId > 0 ? db_fetch_one("SELECT * FROM donors WHERE id = ? AND is_deleted = 0", [$editId], 'i') : null;
    if ($actionMode === 'edit' && !$editDonor) {
        set_flash('danger', 'Donor not found.');
        redirect('pages/donors.php');
    }

    $page_title = $editDonor ? 'Edit Donor: ' . $editDonor['donor_code'] : 'Register New Donor';
    $breadcrumbs = [['label' => 'Donors', 'url' => url('pages/donors.php')], ['label' => $editDonor ? 'Edit' : 'New Registration']];
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="bbms-card p-4">
        <div id="dupAlertBox" class="alert alert-warning d-none small mb-3"></div>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_donor">
            <input type="hidden" name="donor_id" value="<?= (int)($editDonor['id'] ?? 0) ?>">

            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">Full Name (نام) *</label>
                    <input type="text" name="full_name" class="form-control" required value="<?= e($editDonor['full_name'] ?? '') ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">Mobile Number (موبائل) *</label>
                    <input type="text" name="mobile" id="donorMobile" class="form-control" required placeholder="03001234567" value="<?= e($editDonor['mobile'] ?? '') ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold">Blood Group *</label>
                    <select name="blood_group" class="form-select" required>
                        <option value="">Select</option>
                        <?php foreach ($bloodGroups as $bg): ?>
                        <option value="<?= e($bg) ?>" <?= ($editDonor['blood_group'] ?? '') === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">City (شہر) *</label>
                    <input type="text" name="city" list="dnCityList" class="form-control" required placeholder="Enter City" value="<?= e($editDonor['city'] ?? '') ?>">
                    <datalist id="dnCityList">
                        <option value="Gujranwala">
                        <option value="Wazirabad">
                        <option value="Sialkot">
                        <option value="Lahore">
                        <option value="Islamabad">
                        <option value="Rawalpindi">
                    </datalist>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold">Gender *</label>
                    <select name="gender" class="form-select" required>
                        <?php foreach (['Male', 'Female', 'Other'] as $g): ?>
                        <option value="<?= $g ?>" <?= ($editDonor['gender'] ?? 'Male') === $g ? 'selected' : '' ?>><?= $g ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold">Age (Years)</label>
                    <input type="number" name="age_years" class="form-control" min="18" max="65" value="<?= $editDonor ? (int)calculate_age($editDonor['dob']) : 25 ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">Date of Birth (Optional if Age set)</label>
                    <input type="date" name="dob" class="form-control" max="<?= date('Y-m-d') ?>" value="<?= e($editDonor['dob'] ?? '') ?>">
                </div>
                <div class="col-md-5 d-flex align-items-end gap-3 pb-1 flex-wrap">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="consent_signed" id="consentSigned" value="1" required <?= ($editDonor['consent_signed'] ?? 1) ? 'checked' : '' ?>>
                        <label class="form-check-label small fw-semibold" for="consentSigned">Consent Signed *</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="contact_permission" id="contactPerm" value="1" <?= ($editDonor['contact_permission'] ?? 1) ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="contactPerm">Allow Urgent Contact</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="whatsapp_opt_in" id="waOpt" value="1" <?= ($editDonor['whatsapp_opt_in'] ?? 1) ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="waOpt">WhatsApp</label>
                    </div>
                </div>
            </div>

            <details class="mt-3 border rounded p-3 bg-light" <?= ($cnicRequired || $editDonor) ? 'open' : '' ?>>
                <summary class="small fw-semibold text-primary" style="cursor:pointer;">More Details (CNIC, Address, Emergency Contact — Optional)</summary>
                <div class="row g-3 mt-1">
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Father / Husband Name</label>
                        <input type="text" name="father_husband_name" class="form-control form-control-sm" value="<?= e($editDonor['father_husband_name'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">CNIC <?= $cnicRequired ? '*' : '(Optional)' ?></label>
                        <input type="text" name="cnic" id="donorCnic" class="form-control form-control-sm" <?= $cnicRequired ? 'required' : '' ?> placeholder="35202-1234567-1" value="<?= e($editDonor['cnic'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Alternate Number</label>
                        <input type="text" name="alt_mobile" class="form-control form-control-sm" value="<?= e($editDonor['alt_mobile'] ?? '') ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Donor Type</label>
                        <select name="donor_type" class="form-select form-select-sm">
                            <?php foreach (['Voluntary', 'Replacement', 'Directed', 'Other'] as $dt): ?>
                            <option value="<?= $dt ?>" <?= ($editDonor['donor_type'] ?? 'Voluntary') === $dt ? 'selected' : '' ?>><?= $dt ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Area / Sector</label>
                        <input type="text" name="area" class="form-control form-control-sm" placeholder="e.g. G-8/3" value="<?= e($editDonor['area'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Street Address</label>
                        <input type="text" name="address" class="form-control form-control-sm" placeholder="Defaults to city if left blank" value="<?= e($editDonor['address'] ?? '') ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Emergency Contact Name</label>
                        <input type="text" name="emergency_contact_name" class="form-control form-control-sm" value="<?= e($editDonor['emergency_contact_name'] ?? '') ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Emergency Contact Phone</label>
                        <input type="text" name="emergency_contact_phone" class="form-control form-control-sm" value="<?= e($editDonor['emergency_contact_phone'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">General Notes</label>
                        <input type="text" name="notes" class="form-control form-control-sm" value="<?= e($editDonor['notes'] ?? '') ?>">
                    </div>
                    <?php if (has_perm('donors.view_restricted')): ?>
                    <div class="col-12">
                        <label class="form-label small fw-semibold text-danger">Medical Notes (Restricted Access)</label>
                        <textarea name="medical_notes" class="form-control form-control-sm" rows="2"><?= e($editDonor['medical_notes'] ?? '') ?></textarea>
                    </div>
                    <?php endif; ?>
                </div>
            </details>

            <div class="mt-4 d-flex gap-2">
                <button type="submit" class="btn btn-blood"><i class="bi bi-check2-circle me-1"></i><?= $editDonor ? 'Update Donor' : 'Register Donor' ?></button>
                <a href="<?= e(url('pages/donors.php')) ?>" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
    <?php
    $exId = (int)($editDonor['id'] ?? 0);
    $extra_scripts = '<script>
    (function(){
        const mob = document.getElementById("donorMobile");
        const cnic = document.getElementById("donorCnic");
        const box = document.getElementById("dupAlertBox");
        async function checkDup() {
            const m = mob ? mob.value.trim() : "";
            const c = cnic ? cnic.value.trim() : "";
            if (!m && !c) { box.classList.add("d-none"); return; }
            const res = await bbmsFetch("' . e(url('ajax/search.php')) . '?type=check_donor_duplicate&exclude_id=' . $exId . '&mobile=" + encodeURIComponent(m) + "&cnic=" + encodeURIComponent(c));
            if (res.ok && res.duplicates && res.duplicates.length > 0) {
                box.textContent = "Potential duplicate donor found: " + res.duplicates.map(d => d.donor_code + " (" + d.full_name + " - " + d.mobile + ")").join(", ");
                box.classList.remove("d-none");
            } else {
                box.classList.add("d-none");
            }
        }
        if (mob) mob.addEventListener("blur", checkDup);
        if (cnic) cnic.addEventListener("blur", checkDup);
    })();
    </script>';
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

// Donor Search & Listing (default shows real Blood Donors only; purchase/separation vendor entries hidden unless toggled)
$q = trim((string)($_GET['q'] ?? ''));
$bgFilter = trim((string)($_GET['blood_group'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$cityFilter = trim((string)($_GET['city'] ?? ''));
$includeSuppliers = (($_GET['include_suppliers'] ?? '0') === '1');
$showAdvDonor = ($bgFilter !== '' || $statusFilter !== '' || $cityFilter !== '' || $includeSuppliers);

$where = ["d.is_deleted = 0"];
$params = [];
if (!$includeSuppliers) {
    $where[] = "d.donor_type NOT IN ('External Purchase', 'Separation Only')";
    $where[] = "COALESCE(d.mobile, '') NOT LIKE 'SUP-%'";
    $where[] = "COALESCE(d.full_name, '') NOT LIKE 'Separation Service%'";
}
if ($q !== '') {
    $where[] = "(d.donor_code LIKE ? OR d.full_name LIKE ? OR d.mobile LIKE ? OR d.cnic LIKE ? OR d.city LIKE ? OR EXISTS (SELECT 1 FROM donations dn WHERE dn.donor_id = d.id AND dn.donation_code LIKE ?))";
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
}
if ($bgFilter !== '') {
    $where[] = "d.blood_group = ?";
    $params[] = $bgFilter;
}
if ($statusFilter !== '') {
    $where[] = "d.status = ?";
    $params[] = $statusFilter;
}
if ($cityFilter !== '') {
    $where[] = "d.city LIKE ?";
    $params[] = '%' . $cityFilter . '%';
}
$whereSql = implode(' AND ', $where);

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    require_perm('donors.export');
    $expRows = db_fetch_all("SELECT donor_code, full_name, gender, dob, mobile, city, blood_group, donor_type, total_donations, last_donation_date, status FROM donors d WHERE {$whereSql} ORDER BY d.id DESC", $params);
    stream_csv('donors_' . date('Ymd') . '.csv', ['Donor ID', 'Name', 'Gender', 'DOB', 'Mobile', 'City', 'Blood Group', 'Type', 'Total Donations', 'Last Donation', 'Status'], $expRows, 'donors');
}

$total = (int)db_fetch_val("SELECT COUNT(*) FROM donors d WHERE {$whereSql}", $params);
$pg = paginate_params($total, 25);
$donors = db_fetch_all("SELECT d.* FROM donors d WHERE {$whereSql} ORDER BY d.id DESC LIMIT {$pg['per_page']} OFFSET {$pg['offset']}", $params);

$isSimple = is_simple_mode();
$page_title = 'Donors List (خون عطیہ کنندگان)';
$page_subtitle = $includeSuppliers ? 'Showing all records including purchase & separation vendor logs' : 'Clean list of registered & walk-in blood donors (purchase suppliers hidden)';
$breadcrumbs = [['label' => 'Donor Operations'], ['label' => 'Donors List']];
$page_actions = '<div class="d-flex gap-2 flex-wrap">';
if (has_perm('donations.create')) {
    $page_actions .= '<a href="' . e(url('pages/donors.php?action=new')) . '" class="btn btn-sm btn-blood fw-semibold"><i class="bi bi-person-plus me-1"></i>New Donor Entry</a>';
}
$page_actions .= '<button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#donorAdvPanel"><i class="bi bi-sliders me-1"></i>More Filters / Tools</button>';
$page_actions .= '</div>';
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="bbms-card p-3 mb-3">
    <form method="get" class="d-flex gap-2 align-items-center flex-wrap">
        <div class="flex-grow-1" style="min-width:220px;">
            <input type="text" name="q" class="form-control form-control-sm" value="<?= e($q) ?>" placeholder="Search Donor by Name, Mobile, Donor ID, City, or CNIC...">
        </div>
        <div style="width:140px;">
            <select name="blood_group" class="form-select form-select-sm" data-no-search="1">
                <option value="">All Groups</option>
                <?php foreach ($bloodGroups as $bg): ?>
                <option value="<?= e($bg) ?>" <?= $bgFilter === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if ($includeSuppliers): ?><input type="hidden" name="include_suppliers" value="1"><?php endif; ?>
        <button type="submit" class="btn btn-sm btn-blood px-3 fw-semibold"><i class="bi bi-search me-1"></i>Search</button>
        <?php if ($q !== '' || $bgFilter !== '' || $showAdvDonor): ?>
        <a href="<?= e(url('pages/donors.php')) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
        <?php endif; ?>
        <span class="badge bg-light text-dark border ms-auto"><?= $total ?> Donor(s)</span>
    </form>

    <div class="collapse <?= $showAdvDonor ? 'show' : '' ?> mt-3 pt-3 border-top" id="donorAdvPanel">
        <form method="get" class="row g-2 align-items-end">
            <input type="hidden" name="q" value="<?= e($q) ?>">
            <input type="hidden" name="blood_group" value="<?= e($bgFilter) ?>">
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">Status</label>
                <select name="status" class="form-select form-select-sm" data-no-search="1">
                    <option value="">All Status</option>
                    <?php foreach (['Active', 'Deferred', 'Permanently Deferred'] as $st): ?>
                    <option value="<?= $st ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= $st ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">City</label>
                <input type="text" name="city" class="form-control form-control-sm" value="<?= e($cityFilter) ?>" placeholder="City...">
            </div>
            <div class="col-6 col-md-3">
                <div class="form-check form-switch mb-1">
                    <input class="form-check-input" type="checkbox" name="include_suppliers" value="1" id="chkIncSup" <?= $includeSuppliers ? 'checked' : '' ?>>
                    <label class="form-check-label small" for="chkIncSup">Include Purchase / Separation Logs</label>
                </div>
            </div>
            <div class="col-12 col-md-3 d-flex gap-1 justify-content-md-end">
                <button type="submit" class="btn btn-sm btn-dark">Apply</button>
                <?php if (has_perm('donors.export')): ?>
                <a href="<?= e(url('pages/donors.php?' . http_build_query(array_merge($_GET, ['export' => 'csv'])))) ?>" class="btn btn-sm btn-outline-success"><i class="bi bi-download me-1"></i>CSV</a>
                <?php endif; ?>
                <?php if (has_perm('donations.create')): ?>
                <a href="<?= e(url('pages/quick_donate.php')) ?>" class="btn btn-sm btn-outline-danger fw-semibold"><i class="bi bi-heart-pulse me-1"></i>Donor Bleed</a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" style="font-size:0.9rem;">
            <thead>
                <tr>
                    <th>Donor ID</th>
                    <th>Name &amp; Contact</th>
                    <th>City</th>
                    <th>Group</th>
                    <th>Donations</th>
                    <th>Last / Next Eligible</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($donors)): ?>
                <tr><td colspan="8" class="text-center text-muted py-4">No blood donor records found.</td></tr>
            <?php else: foreach ($donors as $d): ?>
                <tr>
                    <td><a href="<?= e(url('pages/donors.php?view=' . $d['id'])) ?>" class="fw-bold text-decoration-none"><?= e($d['donor_code']) ?></a></td>
                    <td>
                        <div class="fw-semibold"><?= e($d['full_name']) ?></div>
                        <div class="text-muted small"><?= e($d['mobile']) ?><?= $d['cnic'] ? ' &bull; ' . e($d['cnic']) : '' ?></div>
                    </td>
                    <td><?= e($d['city']) ?></td>
                    <td><?= blood_group_badge($d['blood_group']) ?></td>
                    <td><span class="fw-semibold"><?= (int)$d['total_donations'] ?></span> <span class="text-muted small">(<?= e($d['donor_type']) ?>)</span></td>
                    <td class="small">
                        <div>Last: <?= format_date($d['last_donation_date']) ?></div>
                        <div class="text-muted">Next: <?= format_date($d['next_eligible_date']) ?></div>
                    </td>
                    <td><?= status_badge($d['status']) ?></td>
                    <td>
                        <div class="d-flex gap-1 flex-wrap">
                            <a href="<?= e(url('pages/donors.php?view=' . $d['id'])) ?>" class="btn btn-sm btn-outline-dark">Profile</a>
                            <?php if (has_perm('donations.create') && $d['status'] === 'Active'): ?>
                            <a href="<?= e(url('pages/quick_donate.php?donor_id=' . $d['id'])) ?>" class="btn btn-sm btn-outline-danger">Donate</a>
                            <?php endif; ?>
                            <?php if (!$isSimple && has_perm('donor_screening.create')): ?>
                            <a href="<?= e(url('pages/donor_screening.php?donor_id=' . $d['id'])) ?>" class="btn btn-sm btn-outline-primary">Screen</a>
                            <?php endif; ?>
                            <?php if (has_perm('donors.delete')): ?>
                            <form method="post" onsubmit="return confirm('Soft-delete donor <?= e($d['donor_code']) ?>?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="soft_delete_donor">
                                <input type="hidden" name="donor_id" value="<?= (int)$d['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <div class="p-3 pt-0"><?= render_pagination($pg, 'pages/donors.php') ?></div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
