<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('issues.view');

bbms_simple_defaults_ensure();
bbms_consumables_ensure();
$bloodGroups = get_blood_groups();
$paymentMethods = get_lookups('payment_method');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    require_perm('issues.issue');
    $uid = (int)current_user()['id'];

    if (($_POST['action'] ?? '') === 'quick_add_hospital') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $hName = trim((string)($_POST['hospital_name'] ?? ''));
            if ($hName === '') {
                throw new RuntimeException('Please enter Hospital Name.');
            }
            $hosp = bbms_create_or_update_quick_hospital($hName, '', $uid);
            echo json_encode([
                'ok' => true,
                'id' => (int)$hosp['id'],
                'hospital_name' => (string)$hosp['hospital_name'],
                'hospital_code' => (string)$hosp['hospital_code'],
            ]);
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if (($_POST['action'] ?? '') === 'quick_add_patient') {
        header('Content-Type: application/json; charset=utf-8');
        db_begin();
        try {
            $hospitalId = bbms_resolve_direct_donor_hospital($_POST);
            $pat = bbms_save_or_link_direct_patient($_POST, $hospitalId, $uid, $bloodGroups, trim((string)($_POST['receiver_phone'] ?? '')));
            $hospRow = db_fetch_one("SELECT id, hospital_code, hospital_name FROM hospitals WHERE id = ? LIMIT 1", [$hospitalId], 'i');
            db_commit();
            echo json_encode([
                'ok' => true,
                'patient' => $pat,
                'hospital' => $hospRow ? [
                    'id' => (int)$hospRow['id'],
                    'hospital_code' => (string)$hospRow['hospital_code'],
                    'hospital_name' => (string)$hospRow['hospital_name'],
                ] : null,
            ]);
        } catch (Throwable $e) {
            db_rollback();
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    $subToken = $_POST['sub_token'] ?? '';
    if (!consume_submission_token('direct_donor_issue', $subToken)) {
        set_flash('warning', 'Duplicate submission blocked.');
        redirect('pages/direct_donor_issue.php');
    }

    try {
        $res = bbms_execute_direct_donor_issue($_POST, $uid, $bloodGroups);
        $keptTxt = $res['kept_count'] > 0
            ? ' | Added Remaining to Stock: ' . implode(', ', $res['kept_labels']) . ' (+' . $res['kept_count'] . ')'
            : '';
        $consTxt = !empty($res['consumables'])
            ? ' | Consumables Deducted: ' . implode(', ', $res['consumables'])
            : '';
        $dueTxt = $res['balance'] > 0 ? ' | Due: ' . format_money($res['balance']) : '';
        set_flash(
            'success',
            "Direct Bleed & Issue Completed ({$res['issue_code']}, {$res['xm_label']}) — Issued {$res['issued_count']} unit(s){$keptTxt}{$consTxt}{$dueTxt}."
        );

        $submitAction = $_POST['submit_action'] ?? 'issue_report';
        if ($submitAction === 'issue_bill') {
            redirect('pages/issue_bill.php?id=' . $res['issue_id']);
        } elseif ($submitAction === 'issue_report') {
            $viewQs = ($res['issued_count'] > 1) ? '&view=per_bag' : '';
            redirect('pages/issue_report.php?id=' . $res['issue_id'] . $viewQs);
        }
        redirect('pages/direct_donor_issue.php?issued_id=' . $res['issue_id']);
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
        redirect('pages/direct_donor_issue.php');
    }
}

$formData = bbms_load_issue_form_data();
$patients = $formData['patients'];
$hospitals = $formData['hospitals'];
$recentIssues = $formData['recentIssues'];
$consumables = array_values(array_filter(
    bbms_get_consumables(),
    fn($c) => stripos(str_replace(['-', ' '], '', (string)$c['item_name']), 'antisera') === false
));

// Load base sale rates for live pricing estimation
$compRates = [];
foreach (db_fetch_all("SELECT code, default_price FROM blood_components WHERE is_deleted = 0 AND code IN ('WB','PRBC','FFP','PLT')") as $cr) {
    $compRates[$cr['code']] = (float)$cr['default_price'];
}
$scrMethods = bbms_get_screening_methods();
$simpleRate = (float)($scrMethods['simple']['rate'] ?? 1500);
$elisaRate = (float)($scrMethods['elisa']['rate'] ?? 3000);

$page_title = 'Replacement Donor Bleed, Separation & Issue';
$page_subtitle = 'ڈونر بلیڈ + سیپریشن + کراس میچ رپورٹ — Bleed family donor, separate PCV/FFP/PLT (issue needed part, keep rest in stock), deduct consumables, and print Report';
$page_actions = '<a href="' . e(url('pages/quick_issue.php')) . '" class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-left me-1"></i>Back to Stock Issue &amp; Report</a>';
$breadcrumbs = [['label' => 'Patient Issue & Report', 'url' => url('pages/quick_issue.php')], ['label' => 'Replacement Donor Bleed & Issue']];
include __DIR__ . '/../includes/layout_start.php';
?>

<?php $justIssuedId = (int)($_GET['issued_id'] ?? 0); ?>
<?php if ($justIssuedId > 0): ?>
<div class="alert alert-success d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div><i class="bi bi-check-circle-fill me-2"></i><strong>Direct Bleed &amp; Issue Saved!</strong> Remaining separated components (if selected), consumables, and billing are updated.</div>
    <div class="d-flex gap-2">
        <a href="<?= e(url('pages/issue_bill.php?id=' . $justIssuedId)) ?>" class="btn btn-sm btn-dark"><i class="bi bi-receipt me-1"></i>Print Bill</a>
        <a href="<?= e(url('pages/issue_report.php?id=' . $justIssuedId)) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-file-earmark-medical me-1"></i>Print Cross Match Report</a>
    </div>
</div>
<?php endif; ?>

<form method="post" id="directBleedForm">
    <?= csrf_field() ?>
    <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('direct_donor_issue')) ?>">

    <div class="row g-3">
        <!-- LEFT COLUMN: 1. Patient -> 2. Donor Bleed -> 3. Separation -> 4. Consumables -->
        <div class="col-12">
            <!-- 1. PATIENT DETAILS -->
            <div class="bbms-card p-3 mb-3">
                <?php
                $ddiPreMode = trim((string)($_GET['mode'] ?? ''));
                $ddiPrePatientId = (int)($_GET['patient_id'] ?? 0);
                $ddiPreBillPartyId = (int)($_GET['bill_party_hospital_id'] ?? 0);
                $ddiPreBleedMode = strtolower(trim((string)($_GET['bleed_mode'] ?? '')));
                $ddiStartExisting = ($ddiPreMode === 'existing' || $ddiPrePatientId > 0);
                $ddiFromWizard = (!empty($_GET['from_wizard']) || $ddiPreBleedMode !== '' || $ddiPrePatientId > 0 || $ddiPreBillPartyId > 0);
                $ddiPreName = trim((string)($_GET['pt_name'] ?? ''));
                $ddiPreAge = trim((string)($_GET['pt_age'] ?? ''));
                $ddiPreGender = trim((string)($_GET['pt_gender'] ?? 'Male'));
                $ddiPreBg = trim((string)($_GET['pt_bg'] ?? ''));
                $ddiPreHospId = (int)($_GET['hospital_id'] ?? 0);
                ?>
                <label class="form-label fw-bold small">1. Patient Details (مریض کی تفصیل)</label>
                <div id="dbPatModeToggleWrap" class="btn-group w-100 mb-3<?= $ddiFromWizard ? ' d-none' : '' ?>" role="group">
                    <input type="radio" class="btn-check" name="patient_mode" id="dbPmNew" value="new" <?= !$ddiStartExisting ? 'checked' : '' ?>>
                    <label class="btn btn-sm btn-outline-danger" for="dbPmNew">New Patient</label>
                    <input type="radio" class="btn-check" name="patient_mode" id="dbPmExisting" value="existing" <?= $ddiStartExisting ? 'checked' : '' ?>>
                    <label class="btn btn-sm btn-outline-primary" for="dbPmExisting">Existing Patient (مریض کھاتہ)</label>
                </div>

                <div id="dbExistingPatFields" class="<?= $ddiStartExisting ? '' : 'd-none ' ?>mb-2">
                    <div id="dbExistingPatSelectWrap" class="<?= ($ddiPrePatientId > 0) ? 'd-none' : '' ?>">
                        <input type="text" class="form-control form-control-sm mb-2" placeholder="Search registered patient by name or phone..." data-filter-select="dbExistingPat">
                        <select name="existing_patient_id" id="dbExistingPat" class="form-select form-select-sm">
                            <option value="">-- Select Registered Patient (مریض منتخب کریں) --</option>
                            <?php foreach ($patients as $pt):
                                $ptDue = (float)($pt['due_balance'] ?? 0);
                                $ptAgeStr = (!empty($pt['age_years']) && (int)$pt['age_years'] > 0) ? ((int)$pt['age_years'] . ' Y / ' . $pt['gender']) : (string)$pt['gender'];
                                $lrParts = !empty($pt['last_recv']) ? explode("\x1F", (string)$pt['last_recv']) : [];
                                $lrBy = trim((string)($lrParts[0] ?? ''));
                                $lrRel = trim((string)($lrParts[1] ?? ''));
                                $lrPhone = trim((string)($lrParts[2] ?? ''));
                                $lrHospId = (int)($lrParts[3] ?? 0);
                                $lrHospName = trim((string)($lrParts[4] ?? ''));
                                $effHospId = (int)($pt['hospital_id'] ?? 0);
                                $effHospNm = (string)($pt['hospital_name'] ?: 'Pvt Hospital');
                                if (($effHospId <= 0 || strcasecmp($effHospNm, 'Pvt Hospital') === 0 || stripos($effHospNm, 'Walk-In') === 0) && $lrHospId > 0) {
                                    $effHospId = $lrHospId;
                                    if ($lrHospName !== '') $effHospNm = $lrHospName;
                                }
                            ?>
                            <option value="<?= e('P:' . (int)$pt['id']) ?>"
                                    <?= ($ddiPrePatientId > 0 && (int)$pt['id'] === $ddiPrePatientId) ? 'selected' : '' ?>
                                    data-name="<?= e($pt['full_name']) ?>"
                                    data-code="<?= e($pt['patient_code']) ?>"
                                    data-age="<?= e((!empty($pt['age_years']) && (int)$pt['age_years'] > 0) ? (string)(int)$pt['age_years'] : '') ?>"
                                    data-gender="<?= e($pt['gender']) ?>"
                                    data-bg="<?= e($pt['blood_group']) ?>"
                                    data-bg-label="<?= e(format_blood_group($pt['blood_group'])) ?>"
                                    data-hosp="<?= $effHospId ?>"
                                    data-hosp-name="<?= e($effHospNm) ?>"
                                    data-doctor="<?= e($pt['consultant_name'] ?? '') ?>"
                                    data-diag="<?= e($pt['diagnosis'] ?? '') ?>"
                                    data-phone="<?= e($pt['contact_phone'] ?? '') ?>"
                                    data-recv-by="<?= e($lrBy) ?>"
                                    data-recv-rel="<?= e($lrRel) ?>"
                                    data-recv-phone="<?= e($lrPhone !== '' ? $lrPhone : (string)($pt['contact_phone'] ?? '')) ?>"
                                    data-due="<?= e(number_format($ptDue, 0)) ?>">
                                <?= e($pt['full_name']) ?> [<?= e($pt['patient_code']) ?>] &bull; <?= e(format_blood_group($pt['blood_group'])) ?> (<?= e($ptAgeStr) ?>)<?= $pt['hospital_name'] ? ' &bull; ' . e($pt['hospital_name']) : '' ?><?= $pt['contact_phone'] ? ' &bull; ' . e($pt['contact_phone']) : '' ?><?= $ptDue > 0 ? ' &bull; Due: PKR ' . number_format($ptDue, 0) : '' ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div id="dbExistingPatPreview" class="mt-2 p-2 rounded border border-success-subtle bg-success-subtle bg-opacity-10 small d-none"></div>
                </div>
                <div id="dbNewPatFields" class="row g-2">
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Patient Full Name *</label>
                        <input type="text" name="new_patient_name" id="dbNewPatName" class="form-control form-control-sm" value="<?= e($ddiPreName) ?>" placeholder="Patient full name">
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label small fw-semibold">Age</label>
                        <input type="number" name="new_patient_age" id="dbNewPatAge" class="form-control form-control-sm" value="<?= e($ddiPreAge) ?>" placeholder="Optional" min="0" max="120">
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label small fw-semibold">Gender</label>
                        <select name="new_patient_gender" id="dbNewPatGender" class="form-select form-select-sm" data-no-search="1">
                            <option value="Male" <?= $ddiPreGender === 'Male' ? 'selected' : '' ?>>Male</option>
                            <option value="Female" <?= $ddiPreGender === 'Female' ? 'selected' : '' ?>>Female</option>
                            <option value="Other" <?= $ddiPreGender === 'Other' ? 'selected' : '' ?>>Other</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-semibold">Blood Group *</label>
                        <select name="new_patient_blood_group" id="dbPatBg" class="form-select form-select-sm" data-no-search="1">
                            <option value="">-- Select Blood Group --</option>
                            <?php foreach ($bloodGroups as $bg): ?>
                            <option value="<?= e($bg) ?>" <?= $ddiPreBg === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="mt-2">
                    <label class="form-label small fw-semibold mb-1">Hospital Name (ہسپتال کا نام)</label>
                    <div id="dbHospSelectWrap">
                        <select name="hospital_id" id="dbHospSelect" class="form-select form-select-sm">
                            <option value="0">Pvt Hospital</option>
                            <option value="__custom__">+ Add New Hospital (ہسپتال شامل کریں)</option>
                            <?php foreach ($hospitals as $hp):
                                if (strcasecmp(trim((string)$hp['hospital_name']), 'Pvt Hospital') === 0 || strcasecmp(trim((string)$hp['hospital_name']), 'Walk-In / Direct Patient Sale') === 0) continue;
                                $hpDue = (float)($hp['due_balance'] ?? 0);
                            ?>
                            <option value="<?= (int)$hp['id'] ?>" <?= $ddiPreHospId === (int)$hp['id'] ? 'selected' : '' ?>><?= e($hp['hospital_name']) ?> [<?= e($hp['hospital_code']) ?>]<?= $hpDue > 0 ? ' (Due: PKR ' . number_format($hpDue, 0) . ')' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div id="dbCustomHospWrap" class="d-none">
                        <div class="input-group input-group-sm">
                            <input type="text" name="custom_hospital_name" id="dbCustomHosp" class="form-control form-control-sm border-primary" placeholder="Type new hospital name (e.g. GMHS)">
                            <button type="button" id="btnQuickSaveHosp" class="btn btn-primary fw-semibold">+ Add</button>
                            <button type="button" id="dbBtnCancelCustomHosp" class="btn btn-outline-secondary" title="Back to Hospital List"><i class="bi bi-x-lg"></i></button>
                        </div>
                        <small class="text-muted">Click <strong>+ Add</strong> to save hospital now (or it auto-saves when you Issue).</small>
                    </div>
                </div>

                <div id="dbNewKhataWrap" class="mt-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div class="form-check mb-0">
                        <input class="form-check-input" type="checkbox" name="link_existing_khata" id="dbLinkKhata" value="1" checked>
                        <label class="form-check-label small text-primary fw-semibold" for="dbLinkKhata">
                            Link to existing Patient Khata if same Patient Name/Phone already exists (مریض کے کھاتے میں جوڑیں)
                        </label>
                    </div>
                    <button type="button" id="btnQuickSavePatient" class="btn btn-sm btn-success fw-semibold">
                        <i class="bi bi-person-plus-fill me-1"></i>+ Add Patient to Khata
                    </button>
                </div>

                <div class="row g-2 mt-2">
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold mb-1">Doctor / Attendant</label>
                        <input type="text" name="doctor_name" class="form-control form-control-sm" value="Attending Physician">
                    </div>
                    <div class="col-md-4" id="dbDiagWrap">
                        <label class="form-label small fw-semibold mb-1">Diagnosis / Note</label>
                        <input type="text" name="new_diagnosis" id="dbNewDiag" class="form-control form-control-sm" placeholder="e.g. Dengue / Platelets">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold mb-1">Remarks</label>
                        <input type="text" name="notes" class="form-control form-control-sm" placeholder="Optional note">
                    </div>
                </div>
            </div>

            <!-- 2. REPLACEMENT DONOR(S) & BLEED DETAILS -->
            <div class="bbms-card p-3 mb-3 border-primary-subtle">
                <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                    <div>
                        <label class="fw-bold small text-primary mb-0"><i class="bi bi-heart-pulse me-1"></i>2. Donor &amp; Bleed Bag Details (ڈونر اور بیگ کی تفصیل)</label>
                        <span class="badge bg-primary-subtle text-primary ms-1">Outside Existing Stock</span>
                    </div>
                </div>
                <div id="donorCardsContainer" class="d-flex flex-column gap-2">
                    <div class="donor-entry-card border rounded p-2 bg-light-subtle" data-donor-idx="0">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="badge bg-dark donor-card-num">Donor #1</span>
                            <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2 btn-remove-donor d-none"><i class="bi bi-x-lg"></i> Remove</button>
                        </div>
                        <div class="row g-2">
                            <div class="col-12 col-md-6">
                                <label class="form-label small fw-semibold mb-1">Donor Name (ڈونر کا نام) *</label>
                                <input type="text" name="donors[0][donor_name]" class="form-control form-control-sm d-name-in" placeholder="Enter donor full name" required>
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label small fw-semibold mb-1">Donor Age *</label>
                                <input type="number" name="donors[0][donor_age]" class="form-control form-control-sm d-age-in" value="" placeholder="Age" min="16" max="80" required>
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label small fw-semibold mb-1">Sex *</label>
                                <select name="donors[0][donor_sex]" class="form-select form-select-sm d-sex-sel" data-no-search="1">
                                    <option value="Male">Male</option>
                                    <option value="Female">Female</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>

                            <div class="col-6 col-md-3">
                                <label class="form-label small fw-semibold mb-1">Blood Group *</label>
                                <select name="donors[0][donor_bg]" class="form-select form-select-sm d-bg-sel" data-no-search="1" required>
                                    <option value="">Select</option>
                                    <?php foreach ($bloodGroups as $bg): ?>
                                    <option value="<?= e($bg) ?>"><?= e(format_blood_group($bg)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-4">
                                <label class="form-label small fw-semibold mb-1">Component Issued *</label>
                                <select name="donors[0][issued_component]" class="form-select form-select-sm d-comp-sel" data-no-search="1" required>
                                    <option value="WB" data-price="<?= (float)($compRates['WB'] ?? 0) ?>" <?= $ddiPreBleedMode === 'wb' ? 'selected' : '' ?>>Whole Blood</option>
                                    <option value="PCV" data-price="<?= (float)($compRates['PRBC'] ?? 0) ?>">PCV</option>
                                    <option value="FFP" data-price="<?= (float)($compRates['FFP'] ?? 0) ?>">FFP</option>
                                    <option value="PLT" data-price="<?= (float)($compRates['PLT'] ?? 0) ?>" <?= $ddiPreBleedMode !== 'wb' ? 'selected' : '' ?>>Platelet (PLT)</option>
                                    <option value="PCV+FFP" data-price="<?= (float)($compRates['PRBC'] ?? 0) + (float)($compRates['FFP'] ?? 0) ?>">PCV + FFP</option>
                                    <option value="PCV+PLT" data-price="<?= (float)($compRates['PRBC'] ?? 0) + (float)($compRates['PLT'] ?? 0) ?>">PCV + Platelet (PLT)</option>
                                    <option value="FFP+PLT" data-price="<?= (float)($compRates['FFP'] ?? 0) + (float)($compRates['PLT'] ?? 0) ?>">FFP + Platelet (PLT)</option>
                                    <option value="PCV+FFP+PLT" data-price="<?= (float)($compRates['PRBC'] ?? 0) + (float)($compRates['FFP'] ?? 0) + (float)($compRates['PLT'] ?? 0) ?>">PCV + FFP + Platelet (PLT)</option>
                                </select>
                            </div>
                            <div class="col-8 col-md-3 d-single-bag-wrap">
                                <label class="form-label small fw-semibold mb-1">Blood Bag # *</label>
                                <input type="text" name="donors[0][bag_number]" class="form-control form-control-sm d-bag-in" placeholder="Bag #" required>
                            </div>
                            <div class="col-4 col-md-2">
                                <label class="form-label small fw-semibold mb-1">Qty</label>
                                <input type="number" name="donors[0][bags_qty]" class="form-control form-control-sm d-qty-in" value="1" min="1" max="10">
                            </div>
                            <div class="col-12 d-none d-combo-bags-wrap"></div>

                            <div class="col-6 col-md-3">
                                <label class="form-label small fw-semibold mb-1">Volume (mL)</label>
                                <input type="number" name="donors[0][volume_ml]" class="form-control form-control-sm d-ml-in" placeholder="Blank = 1 Pint" min="0" max="1000">
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label small fw-semibold mb-1">Time</label>
                                <input type="time" name="donors[0][issue_time]" class="form-control form-control-sm d-time-in" value="<?= e(date('H:i')) ?>">
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label small fw-semibold mb-1">Screening Test Applied (for Report)</label>
                                <div class="d-flex gap-3 pt-1">
                                    <div class="form-check">
                                        <input class="form-check-input scr-radio" type="radio" name="donors[0][screening_method]" id="dbScrSimple0" value="simple" checked data-rate="<?= $simpleRate ?>">
                                        <label class="form-check-label small" for="dbScrSimple0">Simple (Rapid/ICT)</label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input scr-radio" type="radio" name="donors[0][screening_method]" id="dbScrElisa0" value="elisa" data-rate="<?= $elisaRate ?>">
                                        <label class="form-check-label small" for="dbScrElisa0">ELISA Screening</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="mt-2 d-flex justify-content-end">
                    <button type="button" class="btn btn-sm btn-primary fw-semibold" id="btnAddDonorRow" style="max-width:100%;white-space:normal;">
                        <i class="bi bi-person-plus me-1"></i>+ Add Another Donor (مزید ڈونر شامل کریں)
                    </button>
                </div>
            </div>

            <!-- 3. KEEP REMAINING IN STOCK (OPTIONAL) -->
            <div class="bbms-card p-3 mb-3 border-success-subtle" id="dbKeepStockCard">
                <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                    <label class="fw-bold small text-success mb-0"><i class="bi bi-box-arrow-in-down me-1"></i>3. Keep Remaining in Stock (بچا ہوا اسٹاک میں محفوظ کریں)</label>
                    <span class="badge bg-success-subtle text-success">Optional &bull; Adds Only Selected Part</span>
                </div>
                <div id="sepWholeBloodNote" class="alert alert-light border small py-2 mb-0 d-none">
                    Whole Blood selected above &mdash; no remaining separated components to keep in stock.
                </div>
                <div id="sepAllocBoxes" class="border border-success-subtle rounded p-2 bg-success-subtle bg-opacity-10">
                    <div class="row g-2">
                        <?php foreach (['PCV', 'FFP', 'PLT'] as $al): ?>
                        <div class="col-12 col-sm-4">
                            <div class="border border-success-subtle rounded p-2 bg-white h-100">
                                <div class="form-check mb-1">
                                    <input class="form-check-input sep-keep-chk" type="checkbox" name="keep_components[]" id="keep<?= $al ?>" value="<?= $al ?>" data-bag-target="keepBag<?= $al ?>" data-qty-target="keepQty<?= $al ?>">
                                    <label class="form-check-label small fw-semibold" for="keep<?= $al ?>">Keep <?= $al ?> in Stock</label>
                                </div>
                                <div class="d-flex gap-1">
                                    <input type="number" name="keep_qty[<?= $al ?>]" id="keepQty<?= $al ?>" class="form-control form-control-sm sep-keep-qty text-center" value="1" min="1" max="20" style="width:62px;" title="Qty to keep" disabled>
                                    <input type="text" name="keep_bag_numbers[<?= $al ?>]" id="keepBag<?= $al ?>" class="form-control form-control-sm sep-keep-bag" placeholder="Optional Bag #" disabled>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="text-muted mt-2" style="font-size:0.72rem;">Direct-issued component above does not go through Stock In/Out. Only ticked remaining component(s) here enter Available Stock (leave Bag # blank to auto-assign).</div>
                </div>
            </div>

            <!-- 4. CONSUMABLES USED -->
            <div class="bbms-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                    <label class="fw-bold small mb-0"><i class="bi bi-box2-heart text-primary me-1"></i>4. Consumables Used (استعمال ہونے والے بیگ اور کٹس)</label>
                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" id="btnAutoStdConsumables">Fill 1x Available Bag/Kits</button>
                </div>
                <div class="row g-2">
                    <?php foreach ($consumables as $ci):
                        $cId = (int)$ci['id'];
                        $cQty = (int)$ci['quantity'];
                    ?>
                    <div class="col-6 col-sm-4 col-md-2">
                        <div class="border rounded p-2 bg-light-subtle h-100 text-center">
                            <div class="small fw-semibold text-truncate" title="<?= e($ci['item_name']) ?>"><?= e($ci['item_name']) ?></div>
                            <div class="text-muted mb-1" style="font-size:0.68rem;">Stock: <strong class="<?= $cQty > 0 ? 'text-success' : 'text-danger' ?>"><?= $cQty ?></strong></div>
                            <input type="number" name="consumable_qty[<?= $cId ?>]" class="form-control form-control-sm text-center cons-qty-in" data-avail="<?= $cQty ?>" value="0" min="0" max="<?= max(0, $cQty) ?>">
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- 5. Cross Match, Receiver & 6. Billing (stacked below 1-4) -->
        <div class="col-12">
            <div class="bbms-card p-3 mb-3">
                <div class="fw-bold small mb-2">5. Cross Match &amp; Receiver Details</div>
                <div class="btn-group w-100 mb-3" role="group">
                    <input type="radio" class="btn-check" name="crossmatch_mode" id="dbXmCompat" value="compatible" checked>
                    <label class="btn btn-sm btn-outline-success fw-semibold" for="dbXmCompat"><i class="bi bi-check2-circle me-1"></i>Cross Match Compatible</label>
                    <input type="radio" class="btn-check" name="crossmatch_mode" id="dbXmWithout" value="without">
                    <label class="btn btn-sm btn-outline-warning fw-semibold text-dark" for="dbXmWithout"><i class="bi bi-exclamation-circle me-1"></i>Without Cross Match</label>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-12 col-sm-4">
                        <label class="form-label small fw-semibold mb-1">Received By</label>
                        <input type="text" name="received_by" class="form-control form-control-sm" placeholder="Blank = Patient">
                    </div>
                    <div class="col-6 col-sm-4">
                        <label class="form-label small fw-semibold mb-1">Relation</label>
                        <input type="text" name="receiver_relation" class="form-control form-control-sm" placeholder="Optional (e.g. Son)">
                    </div>
                    <div class="col-6 col-sm-4">
                        <label class="form-label small fw-semibold mb-1">Receiver Phone</label>
                        <input type="text" name="receiver_phone" class="form-control form-control-sm" placeholder="0300-...">
                    </div>
                </div>

                <hr class="my-2">
                <div class="fw-bold small mb-2">6. Billing &amp; Payment (چارجز اور وصولی)</div>
                <div class="d-flex justify-content-between small mb-2"><span>Estimated Rate:</span><strong id="dbSubLbl">0.00</strong></div>
                <div class="d-flex justify-content-between align-items-center border-top pt-2 mb-2">
                    <span class="fw-bold">Net / Bill Total (<?= e(setting('currency_symbol', 'PKR')) ?>):</span>
                    <input type="number" step="0.01" min="0" name="custom_total_amount" id="dbNet" class="form-control form-control-sm fw-bold text-end" style="width:130px;font-size:1.05rem;" value="0.00">
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small mb-0">Discount</label>
                        <input type="number" step="0.01" min="0" name="discount_amount" id="dbDiscount" class="form-control form-control-sm" value="" placeholder="0">
                    </div>
                    <div class="col-6">
                        <label class="form-label small mb-0">Payment Method</label>
                        <select name="payment_method" id="dbPayMethod" class="form-select form-select-sm" data-no-search="1">
                            <?php foreach ($paymentMethods as $pm):
                                $pmLabel = $pm['item_label'];
                                $pmText = (strcasecmp($pmLabel, 'Due') === 0) ? 'Due — Receivable (رقم لینی ہے)' : $pmLabel;
                            ?><option value="<?= e($pmLabel) ?>"><?= e($pmText) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1">Paid Amount</label>
                        <input type="number" step="0.01" min="0" name="paid_amount" id="dbPaid" class="form-control form-control-sm fw-bold" value="0">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1 text-danger">Due / Balance</label>
                        <input type="text" id="dbDue" class="form-control form-control-sm fw-bold text-danger bg-light" value="0.00" readonly>
                    </div>
                </div>
                <div class="mb-3 p-2 rounded border border-primary-subtle bg-primary-subtle bg-opacity-10">
                    <label class="form-label small fw-semibold text-primary mb-1" for="dbBillParty">
                        <i class="bi bi-journal-text me-1"></i>Bill To / Party Khata (ادائیگی کس پارٹی کے کھاتے میں لکھنی ہے)
                    </label>
                    <select name="bill_party_hospital_id" id="dbBillParty" class="form-select form-select-sm" data-searchable="1">
                        <option value="0">Same as Patient / Hospital Above (Default)</option>
                        <option value="__custom__">+ Add New Party Khata (نئی پارٹی)</option>
                        <?php foreach ($hospitals as $hp):
                            if (strcasecmp(trim((string)$hp['hospital_name']), 'Pvt Hospital') === 0 || strcasecmp(trim((string)$hp['hospital_name']), 'Walk-In / Direct Patient Sale') === 0) continue;
                            $hpDueB = (float)($hp['due_balance'] ?? 0);
                        ?>
                        <option value="<?= (int)$hp['id'] ?>" <?= $ddiPreBillPartyId === (int)$hp['id'] ? 'selected' : '' ?>><?= e($hp['hospital_name']) ?> [<?= e($hp['hospital_code']) ?>]<?= $hpDueB > 0 ? ' (Due: PKR ' . number_format($hpDueB, 0) . ')' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <input type="text" name="custom_bill_party_name" id="dbCustomBillParty" class="form-control form-control-sm mt-1 d-none" placeholder="Enter Party Khata name (e.g. Jinnah B.B)">
                    <div class="text-muted mt-1" style="font-size:0.68rem;">Report par Patient &amp; Admitted Hospital show honge; Bill / Due select ki hui Party Khata mein jayega.</div>
                </div>
                <div class="alert alert-danger py-2 px-3 small fw-semibold d-none mb-2" id="dbCompatWarn"></div>
                <div class="d-grid gap-2">
                    <button type="submit" name="submit_action" value="issue_report" class="btn btn-blood btn-lg w-100 fw-semibold">
                        <i class="bi bi-file-earmark-medical me-1"></i>Issue &amp; Print Cross Match Report + Consent
                    </button>
                    <div class="row g-2">
                        <div class="col-6">
                            <button type="submit" name="submit_action" value="issue_only" class="btn btn-outline-secondary btn-sm w-100 fw-semibold py-2">
                                <i class="bi bi-check2-circle me-1"></i>Save / Issue Only
                            </button>
                        </div>
                        <div class="col-6">
                            <button type="submit" name="submit_action" value="issue_bill" class="btn btn-dark btn-sm w-100 fw-semibold py-2">
                                <i class="bi bi-receipt me-1"></i>Print Bill
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</form>

<?php
$wbPriceJs = (float)($compRates['WB'] ?? 0);
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const pmNew = document.getElementById("dbPmNew");
    const pmEx = document.getElementById("dbPmExisting");
    const newBox = document.getElementById("dbNewPatFields");
    const exBox = document.getElementById("dbExistingPatFields");
    const newKhata = document.getElementById("dbNewKhataWrap");
    const diagWrap = document.getElementById("dbDiagWrap");
    const newPatName = document.getElementById("dbNewPatName");
    const newPatAge = document.getElementById("dbNewPatAge");
    const newPatGender = document.getElementById("dbNewPatGender");
    const patBg = document.getElementById("dbPatBg");
    const newDiag = document.getElementById("dbNewDiag");
    const exPatSel = document.getElementById("dbExistingPat");
    const exPatPreview = document.getElementById("dbExistingPatPreview");
    const hospSel = document.getElementById("dbHospSelect");
    const hospCustom = document.getElementById("dbCustomHosp");
    const docInput = document.querySelector("input[name=doctor_name]");
    const btnQuickPat = document.getElementById("btnQuickSavePatient");
    let wasAutoFilledFromExisting = false;

    function escH(s) {
        const d = document.createElement("div");
        d.textContent = String(s || "");
        return d.innerHTML.replace(/"/g, "&quot;");
    }
    function setHospitalByIdOrName(hospId, hospName) {
        if (!hospSel) return;
        const idStr = String(hospId || "0");
        const nm = String(hospName || "").trim();
        if (nm.toLowerCase() === "pvt hospital" || nm.toLowerCase().indexOf("walk-in") === 0 || idStr === "0") {
            hospSel.value = "0";
        } else if (hospSel.querySelector("option[value=\"" + idStr + "\"]")) {
            hospSel.value = idStr;
        } else {
            hospSel.value = "0";
        }
        hospSel.dispatchEvent(new Event("bbms:sync"));
        if (typeof syncHospInput === "function") syncHospInput();
    }
    function fillExistingPatientPreview() {
        if (!exPatSel || !exPatPreview) return;
        const opt = exPatSel.options[exPatSel.selectedIndex];
        if (!opt || !opt.value) {
            exPatPreview.classList.add("d-none");
            exPatPreview.innerHTML = "";
            return;
        }
        const name = opt.getAttribute("data-name") || "";
        const code = opt.getAttribute("data-code") || "";
        const age = opt.getAttribute("data-age") || "";
        const gender = opt.getAttribute("data-gender") || "Male";
        const bgVal = opt.getAttribute("data-bg") || "";
        const bgLbl = opt.getAttribute("data-bg-label") || bgVal;
        const hospId = opt.getAttribute("data-hosp") || "0";
        const hospName = opt.getAttribute("data-hosp-name") || "Pvt Hospital";
        const doctor = opt.getAttribute("data-doctor") || "";
        const diag = opt.getAttribute("data-diag") || "";
        const phone = opt.getAttribute("data-phone") || "";
        const recvBy = opt.getAttribute("data-recv-by") || "";
        const recvRel = opt.getAttribute("data-recv-rel") || "";
        const recvPhone = opt.getAttribute("data-recv-phone") || phone;
        const due = opt.getAttribute("data-due") || "0";
        const ageSex = age ? (age + " Y / " + gender) : gender;

        // Auto-fill all visible Patient Details inputs directly
        if (newPatName) newPatName.value = name;
        if (newPatAge) newPatAge.value = age;
        if (newPatGender) newPatGender.value = gender;
        if (patBg) {
            patBg.value = bgVal;
            patBg.dispatchEvent(new Event("change"));
        }
        setHospitalByIdOrName(hospId, hospName);
        if (docInput) docInput.value = doctor || "Attending Physician";
        if (newDiag && diag && diag !== "Hospital Account") newDiag.value = diag;
        const rbIn = document.querySelector("input[name=received_by]");
        const rrIn = document.querySelector("input[name=receiver_relation]");
        const rpIn = document.querySelector("input[name=receiver_phone]");
        if (rbIn && recvBy) rbIn.value = recvBy;
        if (rrIn && recvRel) rrIn.value = recvRel;
        if (rpIn && recvPhone) rpIn.value = recvPhone;
        wasAutoFilledFromExisting = true;

        exPatPreview.innerHTML = ""
            + "<div class=\"d-flex justify-content-between align-items-center flex-wrap gap-2\">"
            + "<div><i class=\"bi bi-person-check-fill text-success me-1\"></i>Loaded from Patient Khata: <strong>" + escH(name) + "</strong> <small class=\"text-muted\">[" + escH(code) + "]</small> &bull; <span class=\"badge bg-danger\">" + escH(bgLbl) + "</span> <span class=\"text-muted\">(" + escH(ageSex) + ")</span></div>"
            + "<div class=\"d-flex align-items-center gap-2\">" + (phone ? "<span class=\"text-muted\"><i class=\"bi bi-telephone me-1\"></i>" + escH(phone) + "</span>" : "") + (due !== "0" ? "<span class=\"badge bg-danger-subtle text-danger border border-danger-subtle\">Due: PKR " + escH(due) + "</span>" : "") + "<button type=\"button\" class=\"btn btn-link btn-sm p-0 text-decoration-none\" id=\"dbBtnChangeExistingPat\">Change</button></div>"
            + "</div>";
        exPatPreview.classList.remove("d-none");
        const chgBtn = document.getElementById("dbBtnChangeExistingPat");
        const selWrap = document.getElementById("dbExistingPatSelectWrap");
        if (chgBtn && selWrap) {
            chgBtn.addEventListener("click", function(){
                selWrap.classList.toggle("d-none");
            });
        }
    }

    function syncMode() {
        const isEx = pmEx.checked;
        if (exBox) exBox.classList.toggle("d-none", !isEx);
        if (newKhata) newKhata.classList.toggle("d-none", isEx);
        if (newPatName) {
            newPatName.required = !isEx;
            newPatName.readOnly = isEx;
            newPatName.classList.toggle("bg-light", isEx);
        }
        if (patBg) patBg.required = !isEx;
        if (exPatSel) exPatSel.required = isEx;
        if (isEx) {
            fillExistingPatientPreview();
        } else if (wasAutoFilledFromExisting) {
            if (newPatName) newPatName.value = "";
            if (newPatAge) newPatAge.value = "";
            if (newPatGender) newPatGender.value = "Male";
            if (patBg) patBg.value = "";
            if (newDiag) newDiag.value = "";
            setHospitalByIdOrName("0", "Pvt Hospital");
            if (docInput) docInput.value = "Attending Physician";
            wasAutoFilledFromExisting = false;
        }
    }
    [pmNew, pmEx].forEach(el => el && el.addEventListener("change", syncMode));
    if (exPatSel) exPatSel.addEventListener("change", fillExistingPatientPreview);
    syncMode();
    if (exPatSel && exPatSel.value) exPatSel.dispatchEvent(new Event("bbms:sync"));
    const billPartyPreEl = document.getElementById("dbBillParty");
    if (billPartyPreEl && billPartyPreEl.value && billPartyPreEl.value !== "0") {
        billPartyPreEl.dispatchEvent(new Event("bbms:sync"));
    }

    if (btnQuickPat) {
        btnQuickPat.addEventListener("click", async function(){
            const pName = newPatName ? newPatName.value.trim() : "";
            const pBg = patBg ? patBg.value.trim() : "";
            if (!pName) { if (newPatName) newPatName.focus(); if (window.bbmsToast) window.bbmsToast("warning", "Please enter Patient Full Name first."); return; }
            if (!pBg) { if (patBg) patBg.focus(); if (window.bbmsToast) window.bbmsToast("warning", "Please select Patient Blood Group."); return; }
            const origHtml = btnQuickPat.innerHTML;
            btnQuickPat.disabled = true;
            btnQuickPat.textContent = "Saving...";
            try {
                const csrfInp = document.querySelector("#directBleedForm input[name=\"csrf_token\"]");
                const linkChk = document.getElementById("dbLinkKhata");
                const recPhoneInp = document.querySelector("input[name=receiver_phone]");
                const fd = new FormData();
                fd.append("csrf_token", csrfInp ? csrfInp.value : "");
                fd.append("action", "quick_add_patient");
                fd.append("new_patient_name", pName);
                fd.append("new_patient_age", newPatAge ? newPatAge.value : "");
                fd.append("new_patient_gender", newPatGender ? newPatGender.value : "Male");
                fd.append("new_patient_blood_group", pBg);
                fd.append("hospital_id", hospSel ? hospSel.value : "0");
                fd.append("custom_hospital_name", hospCustom ? hospCustom.value : "");
                fd.append("doctor_name", docInput ? docInput.value : "");
                fd.append("new_diagnosis", newDiag ? newDiag.value : "");
                fd.append("receiver_phone", recPhoneInp ? recPhoneInp.value : "");
                if (linkChk && linkChk.checked) fd.append("link_existing_khata", "1");

                const resp = await fetch(window.location.href, { method: "POST", body: fd });
                const data = await resp.json();
                if (!resp.ok || !data.ok || !data.patient) throw new Error(data.error || "Unable to save patient.");

                if (data.hospital && data.hospital.id && data.hospital.hospital_name.toLowerCase() !== "pvt hospital") {
                    const hIdStr = String(data.hospital.id);
                    if (hospSel && !hospSel.querySelector("option[value=\"" + hIdStr + "\"]")) {
                        const hOpt = document.createElement("option");
                        hOpt.value = hIdStr;
                        hOpt.textContent = data.hospital.hospital_name + " [" + data.hospital.hospital_code + "]";
                        hospSel.appendChild(hOpt);
                    }
                    setHospitalByIdOrName(hIdStr, data.hospital.hospital_name);
                }

                const pt = data.patient;
                const valKey = "P:" + pt.id;
                let opt = exPatSel ? exPatSel.querySelector("option[value=\"" + valKey + "\"]") : null;
                if (exPatSel && !opt) {
                    opt = document.createElement("option");
                    opt.value = valKey;
                    if (exPatSel.options.length > 1) exPatSel.insertBefore(opt, exPatSel.options[1]);
                    else exPatSel.appendChild(opt);
                }
                if (opt) {
                    const ageTxt = pt.age_years ? (pt.age_years + " Y / " + pt.gender) : pt.gender;
                    opt.setAttribute("data-name", pt.full_name || "");
                    opt.setAttribute("data-code", pt.patient_code || "");
                    opt.setAttribute("data-age", pt.age_years ? String(pt.age_years) : "");
                    opt.setAttribute("data-gender", pt.gender || "Male");
                    opt.setAttribute("data-bg", pt.blood_group || "");
                    opt.setAttribute("data-bg-label", pt.blood_group_label || pt.blood_group || "");
                    opt.setAttribute("data-hosp", String(pt.hospital_id || 0));
                    opt.setAttribute("data-hosp-name", pt.hospital_name || "Pvt Hospital");
                    opt.setAttribute("data-doctor", pt.consultant_name || "");
                    opt.setAttribute("data-diag", pt.diagnosis || "");
                    opt.setAttribute("data-phone", pt.contact_phone || "");
                    opt.setAttribute("data-due", String(Math.round(pt.due_balance || 0)));
                    opt.textContent = pt.full_name + " [" + pt.patient_code + "] • " + (pt.blood_group_label || pt.blood_group) + " (" + ageTxt + ")" + (pt.hospital_name ? " • " + pt.hospital_name : "");
                    exPatSel.value = valKey;
                    exPatSel.dispatchEvent(new Event("bbms:sync"));
                }
                if (pmEx) {
                    pmEx.checked = true;
                    syncMode();
                }
                if (window.bbmsToast) window.bbmsToast("success", (pt.linked ? "Linked existing " : "Saved ") + "Patient \"" + pt.full_name + "\" [" + pt.patient_code + "] to Patient Khata!");
            } catch (err) {
                if (window.bbmsToast) window.bbmsToast("danger", err.message || "Error saving patient.");
                else alert(err.message || "Error saving patient.");
            } finally {
                btnQuickPat.disabled = false;
                btnQuickPat.innerHTML = origHtml;
            }
        });
    }

    const hospSelWrap = document.getElementById("dbHospSelectWrap");
    const hospCustomWrap = document.getElementById("dbCustomHospWrap");
    const btnQuickHosp = document.getElementById("btnQuickSaveHosp");
    const btnCancelCustomHosp = document.getElementById("dbBtnCancelCustomHosp");
    function syncHospInput() {
        const isCustom = (hospSel.value === "__custom__");
        if (hospSelWrap) hospSelWrap.classList.toggle("d-none", isCustom);
        if (hospCustomWrap) hospCustomWrap.classList.toggle("d-none", !isCustom);
        hospCustom.required = isCustom;
        if (!isCustom) hospCustom.value = "";
    }
    if (btnCancelCustomHosp) {
        btnCancelCustomHosp.addEventListener("click", function(){
            hospSel.value = "0";
            hospSel.dispatchEvent(new Event("bbms:sync"));
            syncHospInput();
        });
    }
    hospSel.addEventListener("change", function(){
        syncHospInput();
        if (this.value === "__custom__") {
            setTimeout(function(){ hospCustom.focus(); }, 0);
        }
    });
    if (btnQuickHosp) {
        btnQuickHosp.addEventListener("click", async function(){
            const hName = (hospCustom.value || "").trim();
            if (!hName) { hospCustom.focus(); return; }
            const origHtml = btnQuickHosp.innerHTML;
            btnQuickHosp.disabled = true;
            btnQuickHosp.textContent = "Saving...";
            try {
                const csrfInp = document.querySelector("#directBleedForm input[name=\"csrf_token\"]");
                const fd = new FormData();
                fd.append("csrf_token", csrfInp ? csrfInp.value : "");
                fd.append("action", "quick_add_hospital");
                fd.append("hospital_name", hName);
                const resp = await fetch(window.location.href, { method: "POST", body: fd });
                const data = await resp.json();
                if (!resp.ok || !data.ok) throw new Error(data.error || "Unable to save hospital.");
                let opt = hospSel.querySelector("option[value=\"" + data.id + "\"]");
                if (!opt) {
                    opt = document.createElement("option");
                    opt.value = String(data.id);
                    opt.textContent = data.hospital_name + " [" + data.hospital_code + "]";
                    hospSel.appendChild(opt);
                }
                hospSel.value = String(data.id);
                hospSel.dispatchEvent(new Event("bbms:sync"));
                syncHospInput();
                if (window.bbmsToast) window.bbmsToast("success", "Hospital \"" + data.hospital_name + "\" added & selected!");
            } catch (err) {
                if (window.bbmsToast) window.bbmsToast("danger", err.message || "Error adding hospital.");
                else alert(err.message || "Error adding hospital.");
            } finally {
                btnQuickHosp.disabled = false;
                btnQuickHosp.innerHTML = origHtml;
            }
        });
    }
    syncHospInput();

    const donorContainer = document.getElementById("donorCardsContainer");
    const btnAddDonor = document.getElementById("btnAddDonorRow");
    let nextDonorIdx = 1;

    function syncDonorBgFromPatient(bgVal) {
        if (!bgVal) return;
        donorContainer.querySelectorAll(".d-bg-sel").forEach(sel => {
            if (sel.dataset.userEdited !== "1") {
                sel.value = bgVal;
            }
        });
    }

    patBg.addEventListener("change", function(){
        syncDonorBgFromPatient(this.value);
    });
    if (exPatSel) {
        exPatSel.addEventListener("change", function(){
            const opt = this.options[this.selectedIndex];
            const bg = opt ? (opt.getAttribute("data-bg") || "") : "";
            syncDonorBgFromPatient(bg);
        });
    }
    if (patBg.value) {
        syncDonorBgFromPatient(patBg.value);
    }

    const sepBoxes = document.getElementById("sepAllocBoxes");
    const wbNote = document.getElementById("sepWholeBloodNote");
    const discEl = document.getElementById("dbDiscount");
    const netEl = document.getElementById("dbNet");
    const paidEl = document.getElementById("dbPaid");
    const dueEl = document.getElementById("dbDue");
    const paySel = document.getElementById("dbPayMethod");
    const subLbl = document.getElementById("dbSubLbl");
    let netEdited = false, paidEdited = false;

    function getPayableTotal() {
        const bill = Math.max(0, parseFloat(netEl.value || "0"));
        const disc = Math.max(0, parseFloat(discEl.value || "0"));
        return Math.max(0, bill - disc);
    }
    function updateDue() {
        const net = getPayableTotal();
        const paid = Math.max(0, Math.min(net, parseFloat(paidEl.value || "0")));
        dueEl.value = Math.max(0, net - paid).toFixed(2);
    }
    function syncComboBagsForCard(card) {
        const compSel = card.querySelector(".d-comp-sel");
        const singleWrap = card.querySelector(".d-single-bag-wrap");
        const singleInp = card.querySelector(".d-bag-in");
        const comboWrap = card.querySelector(".d-combo-bags-wrap");
        const idx = card.getAttribute("data-donor-idx") || "0";
        if (!compSel || !comboWrap) return;

        const val = (compSel.value || "").trim();
        if (val.indexOf("+") === -1) {
            comboWrap.classList.add("d-none");
            comboWrap.innerHTML = "";
            if (singleWrap) singleWrap.classList.remove("d-none");
            if (singleInp) singleInp.required = true;
            return;
        }

        const parts = val.split("+").map(s => s.trim()).filter(Boolean);
        if (singleWrap) singleWrap.classList.add("d-none");
        if (singleInp) singleInp.required = false;
        comboWrap.classList.remove("d-none");

        const existingVals = {};
        comboWrap.querySelectorAll("input[data-comp-part]").forEach(inp => {
            existingVals[inp.getAttribute("data-comp-part")] = inp.value;
        });

        let html = "<div class=\"row g-2 p-2 rounded border border-primary-subtle bg-primary-subtle bg-opacity-10\">";
        parts.forEach((p, i) => {
            const pLabel = p === "PLT" ? "Platelet (PLT)" : p;
            const prev = (existingVals[p] !== undefined ? existingVals[p] : (i === 0 && singleInp ? singleInp.value : "")).replace(/"/g, "&quot;");
            html += "<div class=\"col-6 col-md-4\">"
                + "<label class=\"form-label small fw-semibold mb-1\">" + pLabel + " Bag # *</label>"
                + "<input type=\"text\" name=\"donors[" + idx + "][combo_bag_numbers][" + p + "]\" data-comp-part=\"" + p + "\" class=\"form-control form-control-sm d-combo-bag-in\" value=\"" + prev + "\" placeholder=\"" + p + " Bag #\" required>"
                + "</div>";
        });
        html += "</div>";
        comboWrap.innerHTML = html;

        comboWrap.querySelectorAll(".d-combo-bag-in").forEach((inp, i) => {
            if (i === 0 && singleInp) {
                inp.addEventListener("input", () => { singleInp.value = inp.value; });
                singleInp.value = inp.value;
            }
        });
    }

    function recalc() {
        const cards = Array.from(donorContainer.querySelectorAll(".donor-entry-card"));
        const compVals = cards.map(c => (c.querySelector(".d-comp-sel") || {}).value || "PLT");
        const issuedParts = new Set();
        compVals.forEach(v => v.split("+").forEach(p => { if (p.trim()) issuedParts.add(p.trim()); }));
        const allWb = compVals.length > 0 && compVals.every(v => v === "WB");
        sepBoxes.classList.toggle("d-none", allWb);
        wbNote.classList.toggle("d-none", !allWb);
        document.querySelectorAll(".sep-keep-chk").forEach(cb => {
            const alreadyIssuedEverywhere = cards.length > 0 && cards.every(c => {
                const v = (c.querySelector(".d-comp-sel") || {}).value || "";
                return v.split("+").map(s => s.trim()).includes(cb.value);
            });
            cb.disabled = (allWb || alreadyIssuedEverywhere);
            if (allWb || alreadyIssuedEverywhere) cb.checked = false;
            const active = !cb.disabled && cb.checked;
            const targetId = cb.getAttribute("data-bag-target");
            const qtyTargetId = cb.getAttribute("data-qty-target");
            const bagInp = targetId ? document.getElementById(targetId) : null;
            const kQtyInp = qtyTargetId ? document.getElementById(qtyTargetId) : null;
            if (bagInp) {
                bagInp.disabled = !active;
                bagInp.classList.toggle("border-success", active);
                if (!active) bagInp.value = "";
            }
            if (kQtyInp) {
                kQtyInp.disabled = !active;
                if (!active) kQtyInp.value = "1";
            }
        });

        let sub = 0;
        cards.forEach(card => {
            const compSel = card.querySelector(".d-comp-sel");
            const qInp = card.querySelector(".d-qty-in");
            const scrEl = card.querySelector(".scr-radio:checked");
            const q = Math.max(1, parseInt((qInp ? qInp.value : "1") || "1", 10));
            const scrRate = scrEl ? parseFloat(scrEl.getAttribute("data-rate") || "0") : 0;
            const opt = compSel ? compSel.options[compSel.selectedIndex] : null;
            const compPrice = opt ? parseFloat(opt.getAttribute("data-price") || "0") : 0;
            sub += (compPrice + scrRate) * q;
        });

        subLbl.textContent = sub.toFixed(2);
        if (!netEdited) netEl.value = sub.toFixed(2);
        const payable = getPayableTotal();
        const isDue = paySel.value.toLowerCase().indexOf("due") !== -1;
        if (isDue) { paidEl.value = "0.00"; paidEl.readOnly = true; }
        else { paidEl.readOnly = false; if (!paidEdited) paidEl.value = payable.toFixed(2); }
        updateDue();
    }

    function refreshDonorBadges() {
        const cards = Array.from(donorContainer.querySelectorAll(".donor-entry-card"));
        cards.forEach((card, i) => {
            const badge = card.querySelector(".donor-card-num");
            const rm = card.querySelector(".btn-remove-donor");
            if (badge) badge.textContent = "Donor #" + (i + 1);
            if (rm) rm.classList.toggle("d-none", cards.length <= 1);
        });
    }

    function wireDonorCard(card) {
        const compSel = card.querySelector(".d-comp-sel");
        const bgSel = card.querySelector(".d-bg-sel");
        const qInp = card.querySelector(".d-qty-in");
        const rmBtn = card.querySelector(".btn-remove-donor");
        if (bgSel) bgSel.addEventListener("change", () => { bgSel.dataset.userEdited = "1"; });
        if (compSel) compSel.addEventListener("change", () => { syncComboBagsForCard(card); netEdited = false; recalc(); });
        if (qInp) qInp.addEventListener("input", () => { netEdited = false; recalc(); });
        syncComboBagsForCard(card);
        card.querySelectorAll(".scr-radio").forEach(el => el.addEventListener("change", () => { netEdited = false; recalc(); }));
        if (rmBtn) {
            rmBtn.addEventListener("click", function(){
                card.remove();
                refreshDonorBadges();
                netEdited = false;
                recalc();
            });
        }
    }

    wireDonorCard(donorContainer.querySelector(".donor-entry-card"));
    if (btnAddDonor) {
        btnAddDonor.addEventListener("click", addAnotherDonorCard);
    }
    function addAnotherDonorCard() {
            const tpl = donorContainer.querySelector(".donor-entry-card");
            const clone = tpl.cloneNode(true);
            const idx = nextDonorIdx++;
            clone.setAttribute("data-donor-idx", String(idx));
            clone.querySelectorAll("input, select").forEach(el => {
                const nm = el.getAttribute("name");
                if (nm) el.setAttribute("name", nm.replace(/^donors\[\d+\]/, "donors[" + idx + "]"));
                if (el.type === "radio") {
                    const isSim = el.value === "simple";
                    const newId = (isSim ? "dbScrSimple" : "dbScrElisa") + idx;
                    const oldId = el.id;
                    el.id = newId;
                    el.checked = isSim;
                    const lbl = oldId ? clone.querySelector("label[for=\"" + oldId + "\"]") : null;
                    if (lbl) lbl.setAttribute("for", newId);
                } else if (el.classList.contains("d-qty-in")) {
                    el.value = "1";
                } else if (el.classList.contains("d-sex-sel")) {
                    el.value = "Male";
                } else if (el.classList.contains("d-comp-sel")) {
                    el.value = "PLT";
                } else if (el.classList.contains("d-bg-sel")) {
                    el.value = patBg.value || "";
                } else if (el.classList.contains("d-time-in")) {
                    const now = new Date();
                    el.value = String(now.getHours()).padStart(2, "0") + ":" + String(now.getMinutes()).padStart(2, "0");
                } else {
                    el.value = "";
                }
            });
            donorContainer.appendChild(clone);
            wireDonorCard(clone);
            refreshDonorBadges();
            netEdited = false;
            recalc();
            const firstInp = clone.querySelector(".d-name-in");
            if (firstInp) firstInp.focus();
    }

    document.querySelectorAll(".sep-keep-chk").forEach(cb => cb.addEventListener("change", recalc));
    function syncPayableFromInputs() {
        const payable = getPayableTotal();
        if (paySel.value.toLowerCase().indexOf("due") !== -1) paidEl.value = "0.00";
        else if (!paidEdited) paidEl.value = payable.toFixed(2);
        updateDue();
    }
    discEl.addEventListener("input", syncPayableFromInputs);
    paySel.addEventListener("change", () => { paidEdited = false; recalc(); });
    netEl.addEventListener("input", () => { netEdited = true; syncPayableFromInputs(); });
    paidEl.addEventListener("input", () => { paidEdited = true; updateDue(); });

    const btnStdCons = document.getElementById("btnAutoStdConsumables");
    if (btnStdCons) {
        btnStdCons.addEventListener("click", function(){
            document.querySelectorAll(".cons-qty-in").forEach(inp => {
                const av = parseInt(inp.getAttribute("data-avail") || "0", 10);
                inp.value = av >= 1 ? "1" : "0";
            });
        });
    }
    const dbBillPartySel = document.getElementById("dbBillParty");
    const dbCustomBillInp = document.getElementById("dbCustomBillParty");
    if (dbBillPartySel && dbCustomBillInp) {
        dbBillPartySel.addEventListener("change", function(){
            const isCust = this.value === "__custom__";
            dbCustomBillInp.classList.toggle("d-none", !isCust);
            if (isCust) dbCustomBillInp.focus();
        });
    }
    const dbCompatMap = ' . json_encode(bbms_compatibility_map()) . ';
    const dbCompatWarn = document.getElementById("dbCompatWarn");
    const dbSubmitBtns = Array.from(document.querySelectorAll("#directBleedForm button[type=\"submit\"]"));
    const dbForm = document.getElementById("directBleedForm");
    function getDbPatientBg() {
        if (pmEx && pmEx.checked && existingPatSel && existingPatSel.value) {
            if (existingPatSel.value.indexOf("H:") === 0) return "";
            const opt = existingPatSel.options[existingPatSel.selectedIndex];
            return opt ? (opt.getAttribute("data-bg") || "") : "";
        }
        return patBg ? patBg.value : "";
    }
    function checkDbCompat() {
        if (typeof window.bbmsValidateBloodCompat !== "function") return true;
        const items = [];
        donorContainer.querySelectorAll(".donor-entry-card").forEach(function(card, idx){
            const s = card.querySelector(".d-bg-sel");
            if (s && s.value) items.push({ label: "Donor #" + (idx + 1), bg: s.value });
        });
        return window.bbmsValidateBloodCompat(dbCompatMap, getDbPatientBg(), items, dbCompatWarn, dbSubmitBtns);
    }
    if (patBg) patBg.addEventListener("change", checkDbCompat);
    if (existingPatSel) existingPatSel.addEventListener("change", checkDbCompat);
    if (pmNew) pmNew.addEventListener("change", checkDbCompat);
    if (pmEx) pmEx.addEventListener("change", checkDbCompat);
    donorContainer.addEventListener("change", function(e){
        if (e.target && e.target.classList.contains("d-bg-sel")) checkDbCompat();
    });
    if (dbForm) {
        dbForm.addEventListener("submit", function(e){
            if (!checkDbCompat()) e.preventDefault();
        });
    }
    checkDbCompat();
    recalc();
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
