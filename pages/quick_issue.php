<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('issues.view');

bbms_simple_defaults_ensure();
bbms_consumables_ensure();
bbms_ensure_issue_donor_overrides_table();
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

    if (($_POST['action'] ?? '') === 'quick_add_party') {
        try {
            $hosp = bbms_create_or_update_quick_hospital(
                (string)($_POST['quick_party_name'] ?? ''),
                (string)($_POST['quick_party_phone'] ?? ''),
                $uid
            );
            $verb = !empty($hosp['_created']) ? 'added & selected' : 'already existed — selected';
            set_flash('success', "Hospital / Regular Party '{$hosp['hospital_name']}' ({$hosp['hospital_code']}) {$verb}. Pick blood bag(s) below to issue.");
            redirect('pages/quick_issue.php?mode=existing&party=' . urlencode('H:' . (int)$hosp['id']));
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/quick_issue.php?mode=existing&add_party=1');
        }
    }

    if (($_POST['action'] ?? '') === 'mark_issue_share_paid') {
        try {
            $res = bbms_mark_issue_share_paid((int)($_POST['issue_id'] ?? 0), $uid);
            set_flash('success', "Share (" . format_money($res['share_amount']) . ") marked Paid in Cash for {$res['issue_code']}.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/quick_issue.php');
    }

    $postUnitIds = array_values(array_unique(array_filter(array_map('intval', $_POST['unit_ids'] ?? []))));
    $errParams = [];
    if (!empty($postUnitIds)) {
        $errParams['unit_ids'] = implode(',', $postUnitIds);
    }
    if (($_POST['patient_mode'] ?? 'new') === 'existing') {
        $errParams['mode'] = 'existing';
        if (!empty($_POST['existing_patient_id'])) {
            $errParams['party'] = (string)$_POST['existing_patient_id'];
        }
    }
    $errRedirect = 'pages/quick_issue.php' . ($errParams ? ('?' . http_build_query($errParams)) : '');

    if (empty($postUnitIds)) {
        set_flash('danger', 'Please select at least one available blood bag to issue.');
        redirect($errRedirect);
    }
    $donorNamesOv = is_array($_POST['donor_name_override'] ?? null) ? $_POST['donor_name_override'] : [];
    $donorBgsOv = is_array($_POST['donor_bg_override'] ?? null) ? $_POST['donor_bg_override'] : [];
    $compOv = is_array($_POST['component_override'] ?? null) ? $_POST['component_override'] : [];
    $bagNoOv = is_array($_POST['bag_no_override'] ?? null) ? $_POST['bag_no_override'] : [];
    foreach ($postUnitIds as $idx => $pUid) {
        $bagLabel = 'Donor / Bag #' . ($idx + 1);
        if (trim((string)($donorNamesOv[$pUid] ?? '')) === '') {
            set_flash('danger', "$bagLabel: Donor Name is required.");
            redirect($errRedirect);
        }
        if (trim((string)($donorBgsOv[$pUid] ?? '')) === '') {
            set_flash('danger', "$bagLabel: Blood Group is required.");
            redirect($errRedirect);
        }
        if (trim((string)($compOv[$pUid] ?? '')) === '') {
            set_flash('danger', "$bagLabel: Type / Component is required.");
            redirect($errRedirect);
        }
        if (trim((string)($bagNoOv[$pUid] ?? '')) === '') {
            set_flash('danger', "$bagLabel: Blood Bag # is required.");
            redirect($errRedirect);
        }
    }

    $subToken = $_POST['sub_token'] ?? '';
    if (!consume_submission_token('quick_issue', $subToken)) {
        set_flash('warning', 'Duplicate issue submission blocked.');
        redirect($errRedirect);
    }

    try {
        $res = bbms_execute_quick_issue($_POST, $uid, $bloodGroups);
        $consTxt = !empty($res['consumables']) ? ' | Consumables: ' . implode(', ', $res['consumables']) : '';
        $dueText = $res['balance'] > 0 ? ' | Due Balance: ' . format_money($res['balance']) : '';
        set_flash('success', "Issued {$res['qty']} blood bag(s) ({$res['issue_code']}, {$res['xm_label']})! Stock updated (-{$res['qty']}){$consTxt}{$dueText}.");
        $submitAction = $_POST['submit_action'] ?? 'issue_report';
        if ($submitAction === 'issue_bill') {
            redirect('pages/issue_bill.php?id=' . $res['issue_id']);
        } elseif ($submitAction === 'issue_report') {
            $viewQs = ($res['qty'] > 1) ? '&view=per_bag' : '';
            redirect('pages/issue_report.php?id=' . $res['issue_id'] . $viewQs);
        }
        redirect('pages/quick_issue.php?issued_id=' . $res['issue_id']);
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
        redirect($errRedirect);
    }
}

$formData = bbms_load_issue_form_data();
$availableUnits = $formData['availableUnits'];
$patients = $formData['patients'];
$hospitals = $formData['hospitals'];
$recentIssues = $formData['recentIssues'];
$liveActivityFeed = bbms_get_live_activity_feed([], 40);
$consumables = array_values(array_filter(
    bbms_get_consumables(),
    fn($c) => stripos(str_replace(['-', ' '], '', (string)$c['item_name']), 'antisera') === false
));

$initMode = in_array($_GET['mode'] ?? '', ['new', 'existing'], true) ? $_GET['mode'] : 'new';
$preselectParty = trim((string)($_GET['party'] ?? ''));
$preselectUnitIds = array_values(array_unique(array_filter(array_map('intval', array_merge(
    [(int)($_GET['unit_id'] ?? 0)],
    explode(',', (string)($_GET['unit_ids'] ?? ''))
)))));

$linkedRequestId = max(0, (int)($_GET['request_id'] ?? 0));
$linkedRequest = null;
if ($linkedRequestId > 0) {
    $linkedRequest = db_fetch_one(
        "SELECT br.*, p.full_name AS pat_name, p.age_years AS pat_age, p.gender AS pat_gender,
                p.contact_phone AS pat_phone, p.diagnosis AS pat_diagnosis,
                h.hospital_name, bc.name AS comp_name, bc.short_code AS comp_short
         FROM blood_requests br
         INNER JOIN patients p ON p.id = br.patient_id
         INNER JOIN hospitals h ON h.id = br.hospital_id
         INNER JOIN blood_components bc ON bc.id = br.component_id
         WHERE br.id = ? AND br.is_deleted = 0
           AND br.status IN ('Submitted','Pending Approval','Approved','Partially Fulfilled')",
        [$linkedRequestId],
        'i'
    ) ?: null;
    if ($linkedRequest) {
        $initMode = 'new';
    }
}
$prePatName = $linkedRequest ? (string)$linkedRequest['pat_name'] : '';
$prePatAge = $linkedRequest ? ($linkedRequest['pat_age'] > 0 ? (string)(int)$linkedRequest['pat_age'] : '') : '';
$prePatGender = $linkedRequest ? (string)($linkedRequest['pat_gender'] ?: 'Male') : 'Male';
$prePatBg = $linkedRequest ? (string)$linkedRequest['blood_group'] : '';
if ($prePatBg === '' && !empty($preselectUnitIds)) {
    foreach ($availableUnits as $auPre) {
        if (in_array((int)$auPre['id'], $preselectUnitIds, true) && in_array($auPre['_bg'], $bloodGroups, true)) {
            $prePatBg = (string)$auPre['_bg'];
            break;
        }
    }
}
$preHospId = $linkedRequest ? (int)$linkedRequest['hospital_id'] : 0;
$preDoctor = $linkedRequest ? ((string)$linkedRequest['doctor_name'] ?: 'Attending Physician') : 'Attending Physician';
$preDiag = $linkedRequest ? (string)($linkedRequest['clinical_indication'] ?: '') : '';
$preRemarks = $linkedRequest ? (string)($linkedRequest['remarks'] ?: '') : '';
$preRecvPhone = $linkedRequest ? (string)($linkedRequest['pat_phone'] ?: '') : '';

$preCheckedUnitsCount = 0;
foreach ($availableUnits as $au) {
    if (!empty($preselectUnitIds) && in_array((int)$au['id'], $preselectUnitIds, true)) {
        $preCheckedUnitsCount++;
    }
}

$page_title = 'Patient Issue & Cross Match Report';
$page_subtitle = 'مریض انٹری اور کراس میچ رپورٹ — Select bag(s) from stock, add/link patient Khata, edit donor/bag report details, and print Report + Consent';
$page_actions = '<div class="d-flex flex-wrap gap-2">'
    . '<a href="' . e(url('pages/inventory.php?status=Available')) . '" class="btn btn-sm btn-outline-primary"><i class="bi bi-droplet-half me-1"></i>Pick from Bags Stock</a>'
    . '<a href="' . e(url('pages/direct_donor_issue.php')) . '" class="btn btn-sm btn-outline-danger"><i class="bi bi-heart-pulse me-1"></i>Replacement Bleed (New Donor)</a>'
    . '<a href="' . e(url('pages/bulk_sale.php')) . '" class="btn btn-sm btn-outline-dark"><i class="bi bi-truck me-1"></i>Bulk Stock Out / Party Sale</a>'
    . '</div>';
$breadcrumbs = [['label' => 'Patient Issue & Report']];
include __DIR__ . '/../includes/layout_start.php';
?>

<?php $justIssuedId = (int)($_GET['issued_id'] ?? 0); ?>
<?php if ($justIssuedId > 0): ?>
<div class="alert alert-success d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div><i class="bi bi-check-circle-fill me-2"></i><strong>Blood Bag(s) Issued Successfully!</strong> Stock deducted and payment/due recorded.</div>
    <div class="d-flex gap-2">
        <a href="<?= e(url('pages/issue_bill.php?id=' . $justIssuedId)) ?>" class="btn btn-sm btn-dark"><i class="bi bi-receipt me-1"></i>Print Bill</a>
        <a href="<?= e(url('pages/issue_report.php?id=' . $justIssuedId)) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-file-earmark-medical me-1"></i>Print Cross Match Report</a>
    </div>
</div>
<?php endif; ?>

<form method="post" id="quickIssueForm">
    <?= csrf_field() ?>
    <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('quick_issue')) ?>">
    <?php if ($linkedRequest):
        $reqRemBags = max(1, (int)$linkedRequest['units_requested'] - (int)$linkedRequest['units_fulfilled']);
    ?>
    <input type="hidden" name="linked_request_id" value="<?= (int)$linkedRequest['id'] ?>">
    <div class="alert alert-warning d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <i class="bi bi-journal-medical me-1"></i>
            <strong>Following Up Waiting Request <?= e($linkedRequest['request_code']) ?>:</strong>
            <?= e($prePatName) ?> (<?= $prePatAge !== '' ? (int)$prePatAge . 'Y / ' : '' ?><?= e($prePatGender) ?>) &bull;
            Needs <?= blood_group_badge($prePatBg) ?> <strong><?= $reqRemBags ?> Bag<?= $reqRemBags === 1 ? '' : 's' ?></strong> (<?= e($linkedRequest['comp_short']) ?>) &bull;
            <?= e($linkedRequest['hospital_name']) ?>
        </div>
        <a href="<?= e(url('pages/quick_issue.php')) ?>" class="btn btn-sm btn-outline-dark py-0 px-2">Clear Link</a>
    </div>
    <?php endif; ?>

    <div class="row g-3">
        <!-- LEFT COLUMN: Sequential Steps 1 -> 2 -> 3 -> 4 -> 5 -->
        <div class="col-lg-8">
            <!-- 1. PATIENT DETAILS (Matches Replacement Bleed Clean UI) -->
            <div class="bbms-card p-3 mb-3">
                <label class="form-label fw-bold small">1. Patient Details (مریض کی تفصیل)</label>
                <div class="btn-group w-100 mb-3" role="group">
                    <input type="radio" class="btn-check" name="patient_mode" id="pmNew" value="new" <?= $initMode === 'new' ? 'checked' : '' ?>>
                    <label class="btn btn-sm btn-outline-danger" for="pmNew">New Patient</label>
                    <input type="radio" class="btn-check" name="patient_mode" id="pmExisting" value="existing" <?= $initMode === 'existing' ? 'checked' : '' ?>>
                    <label class="btn btn-sm btn-outline-primary" for="pmExisting">Existing Patient (مریض کھاتہ)</label>
                </div>

                <div id="existingPatFields" class="d-none mb-2">
                    <input type="text" class="form-control form-control-sm mb-2" placeholder="Search registered patient or party by name or phone..." data-filter-select="qiExistingPat">
                    <select name="existing_patient_id" id="qiExistingPat" class="form-select form-select-sm">
                        <option value="">-- Select Registered Patient (مریض منتخب کریں) --</option>
                        <optgroup label="Registered Patients (مریض کھاتہ)">
                        <?php foreach ($patients as $pt):
                            $ptDue = (float)($pt['due_balance'] ?? 0);
                            $ptKey = bbms_party_key_from_row((string)$pt['full_name'], $pt['contact_phone'] ?? '', (int)($pt['hospital_id'] ?? 0));
                            $ptVal = 'P:' . (int)$pt['id'];
                            $ptAgeStr = (!empty($pt['age_years']) && (int)$pt['age_years'] > 0) ? ((int)$pt['age_years'] . ' Y / ' . $pt['gender']) : (string)$pt['gender'];
                        ?>
                        <option value="<?= e($ptVal) ?>"
                                <?= $preselectParty === $ptVal ? 'selected' : '' ?>
                                data-type="patient"
                                data-name="<?= e($pt['full_name']) ?>"
                                data-code="<?= e($pt['patient_code']) ?>"
                                data-age="<?= e((!empty($pt['age_years']) && (int)$pt['age_years'] > 0) ? (string)(int)$pt['age_years'] : '') ?>"
                                data-gender="<?= e($pt['gender']) ?>"
                                data-bg="<?= e($pt['blood_group']) ?>"
                                data-bg-label="<?= e(format_blood_group($pt['blood_group'])) ?>"
                                data-hosp="<?= (int)($pt['hospital_id'] ?? 0) ?>"
                                data-hosp-name="<?= e($pt['hospital_name'] ?: 'Pvt Hospital') ?>"
                                data-doctor="<?= e($pt['consultant_name'] ?? '') ?>"
                                data-diag="<?= e($pt['diagnosis'] ?? '') ?>"
                                data-phone="<?= e($pt['contact_phone'] ?? '') ?>"
                                data-due="<?= e(number_format($ptDue, 2, '.', '')) ?>"
                                data-khata="<?= e(url('pages/party_ledger.php?mode=patient&key=' . urlencode($ptKey))) ?>">
                            <?= e($pt['full_name']) ?> [<?= e($pt['patient_code']) ?>] &bull; <?= e(format_blood_group($pt['blood_group'])) ?> (<?= e($ptAgeStr) ?>)<?= $pt['hospital_name'] ? ' &bull; ' . e($pt['hospital_name']) : '' ?><?= $pt['contact_phone'] ? ' &bull; ' . e($pt['contact_phone']) : '' ?><?= $ptDue > 0 ? ' &bull; Due: PKR ' . number_format($ptDue, 0) : '' ?>
                        </option>
                        <?php endforeach; ?>
                        </optgroup>
                        <optgroup label="Hospitals / Regular Parties (ہسپتال / پارٹیز)">
                        <?php foreach ($hospitals as $hp):
                            if ($hp['hospital_name'] === 'Walk-In / Direct Counter' || strcasecmp(trim((string)$hp['hospital_name']), 'Pvt Hospital') === 0) continue;
                            $hpDue = (float)($hp['due_balance'] ?? 0);
                            $hpVal = 'H:' . (int)$hp['id'];
                            $hpPhone = ($hp['contact_phone'] && $hp['contact_phone'] !== '—' && $hp['contact_phone'] !== '0000-0000000') ? $hp['contact_phone'] : '';
                        ?>
                        <option value="<?= e($hpVal) ?>"
                                <?= $preselectParty === $hpVal ? 'selected' : '' ?>
                                data-type="hospital"
                                data-name="<?= e($hp['hospital_name']) ?>"
                                data-bg=""
                                data-hosp="<?= (int)$hp['id'] ?>"
                                data-hosp-name="<?= e($hp['hospital_name']) ?>"
                                data-due="<?= e(number_format($hpDue, 2, '.', '')) ?>"
                                data-code="<?= e($hp['hospital_code']) ?>"
                                data-khata="<?= e(url('pages/party_ledger.php?mode=hospital&key=' . (int)$hp['id'])) ?>">
                            <?= e($hp['hospital_name']) ?> (Hospital) [<?= e($hp['hospital_code']) ?>]<?= $hpPhone ? ' — ' . e($hpPhone) : '' ?><?= $hpDue > 0 ? ' [Due: PKR ' . number_format($hpDue, 0) . ']' : '' ?>
                        </option>
                        <?php endforeach; ?>
                        </optgroup>
                    </select>
                    <div id="qiPartyKhataBanner" class="alert alert-info py-2 px-3 small mt-2 mb-0 d-none d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <i class="bi bi-journal-text me-1"></i>
                            <strong id="qiPreviewTitle"></strong> &bull;
                            <strong>Code:</strong> <code id="qiKhataCode"></code> &bull;
                            <strong>Previous Due (سابقہ بقایا):</strong> <span id="qiKhataDue" class="fw-bold text-primary"></span>
                        </div>
                        <a href="#" id="qiKhataLink" target="_blank" class="btn btn-sm btn-primary py-0 px-2">View Khata / Collect</a>
                    </div>
                </div>

                <div id="newPatFields" class="row g-2">
                    <div class="col-12">
                        <label class="form-label small fw-semibold" id="lblPatName">Patient Full Name *</label>
                        <input type="text" name="new_patient_name" id="qiNewPatName" class="form-control form-control-sm" value="<?= e($prePatName) ?>" placeholder="Patient full name">
                    </div>
                    <div class="col-6 col-md-2" id="newPatAgeWrap">
                        <label class="form-label small fw-semibold">Age</label>
                        <input type="number" name="new_patient_age" id="qiNewPatAge" class="form-control form-control-sm" value="<?= e($prePatAge) ?>" placeholder="Optional" min="0" max="120">
                    </div>
                    <div class="col-6 col-md-3" id="newPatGenderWrap">
                        <label class="form-label small fw-semibold">Gender</label>
                        <select name="new_patient_gender" id="qiNewPatGender" class="form-select form-select-sm" data-no-search="1">
                            <?php foreach (['Male', 'Female', 'Other'] as $gd): ?>
                            <option value="<?= $gd ?>" <?= $prePatGender === $gd ? 'selected' : '' ?>><?= $gd ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-3" id="newPatBgWrap">
                        <label class="form-label small fw-semibold">Blood Group</label>
                        <select name="new_patient_blood_group" id="newPatBg" class="form-select form-select-sm" data-no-search="1">
                            <option value="">Auto from Bag</option>
                            <?php foreach ($bloodGroups as $bg): ?><option value="<?= e($bg) ?>" <?= $prePatBg === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-4" id="qiNeedCompWrap">
                        <label class="form-label small fw-semibold">Required Product (بلڈ / ایف ایف پی)</label>
                        <select id="qiNeedComp" class="form-select form-select-sm fw-semibold" data-no-search="1">
                            <option value="blood">Whole Blood / RBC / PLT</option>
                            <option value="ffp">FFP (Fresh Frozen Plasma)</option>
                            <option value="all">All (Blood Group + FFP)</option>
                        </select>
                    </div>
                </div>

                <div class="mt-2" id="qiHospitalWrap">
                    <label class="form-label small fw-semibold mb-1">Hospital Name (ہسپتال کا نام)</label>
                    <div id="qiHospitalSelectWrap">
                        <select name="hospital_id" id="qiHospitalSelect" class="form-select form-select-sm">
                            <option value="0">Pvt Hospital</option>
                            <option value="__custom__">+ Add New Hospital (ہسپتال شامل کریں)</option>
                            <?php foreach ($hospitals as $hp):
                                if (strcasecmp(trim((string)$hp['hospital_name']), 'Pvt Hospital') === 0 || strcasecmp(trim((string)$hp['hospital_name']), 'Walk-In / Direct Counter') === 0) continue;
                                $hpDue = (float)($hp['due_balance'] ?? 0);
                            ?><option value="<?= (int)$hp['id'] ?>" <?= $preHospId === (int)$hp['id'] ? 'selected' : '' ?>><?= e($hp['hospital_name']) ?> [<?= e($hp['hospital_code']) ?>]<?= $hpDue > 0 ? ' (Due: PKR ' . number_format($hpDue, 0) . ')' : '' ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div id="qiCustomHospWrap" class="d-none">
                        <div class="input-group input-group-sm">
                            <input type="text" name="custom_hospital_name" id="qiCustomHospital" class="form-control form-control-sm border-primary" placeholder="Type new hospital name (e.g. GMHS)">
                            <button type="button" id="btnQuickSaveHosp" class="btn btn-primary fw-semibold">+ Add</button>
                            <button type="button" id="btnCancelCustomHosp" class="btn btn-outline-secondary" title="Back to Hospital List"><i class="bi bi-x-lg"></i></button>
                        </div>
                        <small class="text-muted">Click <strong>+ Add</strong> to save hospital now (or it auto-saves when you Issue).</small>
                    </div>
                </div>

                <div id="newPatKhataWrap" class="mt-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div class="form-check mb-0">
                        <input class="form-check-input" type="checkbox" name="link_existing_khata" id="chkLinkKhata" value="1" checked>
                        <label class="form-check-label small text-primary fw-semibold" for="chkLinkKhata">
                            Link to existing Patient Khata if same Name/Phone already exists (مریض کے کھاتے میں جوڑیں)
                        </label>
                    </div>
                    <button type="button" id="btnQuickSavePatient" class="btn btn-sm btn-success fw-semibold">
                        <i class="bi bi-person-plus-fill me-1"></i>+ Add Patient to Khata
                    </button>
                </div>

                <details class="mt-2">
                    <summary class="small text-muted fw-semibold" style="cursor:pointer;">Optional Notes (Doctor / Diagnosis / Remarks)</summary>
                    <div class="row g-2 mt-1">
                        <div class="col-md-4" id="qiDoctorWrap">
                            <label class="form-label small fw-semibold mb-1">Doctor / Attendant</label>
                            <input type="text" name="doctor_name" id="qiDoctorIn" class="form-control form-control-sm" value="<?= e($preDoctor) ?>">
                        </div>
                        <div class="col-md-4" id="newPatDiagWrap">
                            <label class="form-label small fw-semibold mb-1">Diagnosis / Note</label>
                            <input type="text" name="new_diagnosis" id="qiNewDiag" class="form-control form-control-sm" value="<?= e($preDiag) ?>" placeholder="e.g. Surgery / Anemia">
                        </div>
                        <div class="col-md-4" id="qiRemarksWrap">
                            <label class="form-label small fw-semibold mb-1">Remarks</label>
                            <input type="text" name="notes" class="form-control form-control-sm" value="<?= e($preRemarks) ?>" placeholder="Optional note">
                        </div>
                    </div>
                </details>

                <!-- 3-Mode Unified Issue Switcher -->
                <div class="mt-3 pt-2 border-top">
                    <div class="small fw-bold text-dark mb-1"><i class="bi bi-diagram-3 me-1 text-primary"></i>Select Issue Mode (طریقہ منتخب کریں):</div>
                    <div class="row g-2" id="qiModeBar">
                        <div class="col-4">
                            <button type="button" class="btn btn-sm btn-primary w-100 fw-semibold">
                                <i class="bi bi-droplet-fill me-1"></i>Issue from Stock
                            </button>
                        </div>
                        <div class="col-4">
                            <button type="button" class="btn btn-sm btn-outline-danger w-100 fw-semibold" id="qiGoDirectBleed">
                                <i class="bi bi-heart-pulse me-1"></i>Direct Bleed
                            </button>
                        </div>
                        <div class="col-4">
                            <button type="button" class="btn btn-sm btn-outline-warning text-dark w-100 fw-semibold" id="qiGoComponents">
                                <i class="bi bi-layers-half me-1"></i>Components / Separation
                            </button>
                        </div>
                    </div>
                </div>
                <script>
                (function () {
                    function buildCarrierQs() {
                        const name = (document.getElementById('qiNewPatName')?.value || '').trim();
                        const age = (document.getElementById('qiNewPatAge')?.value || '').trim();
                        const gender = (document.getElementById('qiNewPatGender')?.value || '').trim();
                        const bg = (document.getElementById('newPatBg')?.value || '').trim();
                        const hSel = document.getElementById('qiHospitalSelect');
                        const hospId = (hSel && hSel.value && hSel.value !== '__custom__' && hSel.value !== '0') ? hSel.value : '';
                        const p = new URLSearchParams();
                        if (name) p.set('pt_name', name);
                        if (age) p.set('pt_age', age);
                        if (gender) p.set('pt_gender', gender);
                        if (bg) p.set('pt_bg', bg);
                        if (hospId) p.set('hospital_id', hospId);
                        const qs = p.toString();
                        return qs ? ('?' + qs) : '';
                    }
                    document.getElementById('qiGoDirectBleed')?.addEventListener('click', function () {
                        window.location.href = <?= json_encode(url('pages/direct_donor_issue.php')) ?> + buildCarrierQs();
                    });
                    document.getElementById('qiGoComponents')?.addEventListener('click', function () {
                        window.location.href = <?= json_encode(url('pages/separation_only.php')) ?> + buildCarrierQs();
                    });
                })();
                </script>
            </div>

            <!-- 2. SELECTED BLOOD BAG(S) & DONOR DETAILS FOR REPORT -->
            <div class="bbms-card p-3 mb-3 border-primary-subtle">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                    <div>
                        <label class="fw-bold small text-primary mb-0"><i class="bi bi-droplet-fill me-1"></i>2. Selected Blood Bag(s) &amp; Donor Details (ڈونر اور بیگ کی تفصیل)</label>
                        <span class="badge bg-primary-subtle text-primary ms-1"><?= count($availableUnits) ?> In Stock</span>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 fw-semibold" id="btnToggleStockPicker">
                        <i class="bi bi-list-check me-1"></i><?= $preCheckedUnitsCount > 0 ? 'Pick / Add More Bags from Stock' : 'Hide Stock Bag Picker' ?>
                    </button>
                </div>

                <!-- Selected Bag Cards (Auto-populated for every checked bag; editable for Cross Match Report) -->
                <div id="selectedBagsDetailWrap" class="mb-2 <?= $preCheckedUnitsCount > 0 ? '' : 'd-none' ?>">
                    <div class="d-flex justify-content-end mb-1 d-none" id="qiCopyDonorBar">
                        <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" id="btnQiCopyDonorAll" title="Copy Bag #1 Donor Name, Age & Sex to remaining selected bags">
                            <i class="bi bi-files me-1"></i>Copy #1 Donor Info &rarr; All Bags
                        </button>
                    </div>
                    <div id="selectedBagsDetailList" class="d-flex flex-column gap-2"></div>
                </div>

                <!-- Available Bags Picker Table (Auto-collapsed when bags came preselected from Inventory) -->
                <div id="qiStockPickerWrap" class="<?= $preCheckedUnitsCount > 0 ? 'd-none border-top pt-2 mt-2' : '' ?>">
                    <div class="d-flex gap-1 flex-wrap justify-content-end align-items-center mb-2">
                        <select id="filterBagBg" class="form-select form-select-sm" style="width:120px;" data-no-search="1">
                            <option value="">All Groups</option>
                            <?php foreach ($bloodGroups as $bg): ?><option value="<?= e($bg) ?>" <?= ($preCheckedUnitsCount === 0 && $prePatBg === $bg) ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option><?php endforeach; ?>
                            <option value="FFP">FFP</option>
                        </select>
                        <select id="filterBagComp" class="form-select form-select-sm" style="width:140px;" data-no-search="1">
                            <option value="all">All Products</option>
                            <option value="blood">Blood (WB/RBC/PLT)</option>
                            <option value="ffp">FFP (Plasma)</option>
                        </select>
                        <input type="text" id="filterBagTxt" class="form-control form-control-sm" style="width:170px;" placeholder="Search Bag #, Comp, Supplier...">
                        <div class="input-group input-group-sm" style="width:128px;" title="Quick-pick N visible bags from stock">
                            <input type="number" id="qiQuickQty" class="form-control bg-white" value="1" min="1" max="50">
                            <button type="button" class="btn btn-outline-primary fw-semibold" id="btnQiPickQty">Pick N</button>
                        </div>
                    </div>
                    <div class="table-responsive" style="max-height: 320px; overflow-y: auto;">
                        <table class="table table-sm table-hover align-middle mb-0 small" id="availBagsTable" data-sortable="1" data-init-sort-col="6" data-init-sort-dir="asc">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th style="width:32px;" data-no-sort="1">Pick</th>
                                    <th>Bag #</th>
                                    <th>Group</th>
                                    <th>Component</th>
                                    <th>Supplier / Source</th>
                                    <th>Screening</th>
                                    <th>Collected</th>
                                    <th>Expiry</th>
                                    <th class="text-end">Rate</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($availableUnits as $au):
                                    $dispBag = bbms_display_bag_no($au['barcode']);
                                    $isPreUnit = (!empty($preselectUnitIds) && in_array((int)$au['id'], $preselectUnitIds, true));
                                    $auSrc = $au['_source'] ?? bbms_describe_unit_source($au);
                                    $isFfpRow = (strcasecmp(trim((string)$au['_bg']), 'FFP') === 0 || strcasecmp(trim((string)($au['comp_code'] ?? '')), 'FFP') === 0);
                                ?>
                                <tr class="bag-row<?= $isPreUnit ? ' table-primary' : '' ?>" data-bg="<?= e($au['_bg']) ?>" data-is-ffp="<?= $isFfpRow ? '1' : '0' ?>" data-search="<?= e(strtolower(($dispBag !== '' ? $dispBag : 'no bag') . ' ' . $au['_bg'] . ' ' . format_blood_group($au['_bg']) . ' ' . $au['comp_code'] . ' ' . $au['_method'] . ($isFfpRow ? ' ffp plasma' : '') . ' ' . ($auSrc['search'] ?? ''))) ?>">
                                    <td>
                                        <input type="checkbox" class="form-check-input bag-chk" name="unit_ids[]" value="<?= (int)$au['id'] ?>" <?= $isPreUnit ? 'checked' : '' ?>
                                               data-price="<?= e($au['_price']) ?>"
                                               data-bg="<?= e($au['_bg']) ?>"
                                               data-comp="<?= e($au['comp_code']) ?>"
                                               data-bagno="<?= e($au['_bag_no']) ?>"
                                               data-donor-name="<?= e($au['_donor_name']) ?>"
                                               data-donor-age="<?= e($au['_donor_age']) ?>"
                                               data-donor-sex="<?= e($au['_donor_sex']) ?>"
                                               data-donor-agesex="<?= e($au['_donor_age_sex']) ?>">
                                    </td>
                                    <td><?= $dispBag !== '' ? '<code>' . e($dispBag) . '</code>' : '<span class="text-muted">—</span>' ?></td>
                                    <td><?= blood_group_badge($au['_bg']) ?></td>
                                    <td data-sort-val="<?= e($au['comp_code'] . ' ' . sprintf('%05d', (int)$au['volume_ml'])) ?>"><?= e($au['comp_code']) ?> <span class="text-muted">(<?= (int)$au['volume_ml'] ?>mL)</span></td>
                                    <td data-sort-val="<?= e(strtolower($auSrc['name'] . ' ' . $auSrc['path'])) ?>">
                                        <div class="fw-semibold text-dark" style="line-height:1.15;"><?= e($auSrc['name']) ?></div>
                                        <span class="badge <?= e($auSrc['badge_cls']) ?>" style="font-size:0.62rem;"><?= e($auSrc['path']) ?></span>
                                    </td>
                                    <td><span class="badge bg-light text-dark border"><?= e($au['_method']) ?></span></td>
                                    <td data-sort-val="<?= (int)strtotime((string)($au['collection_datetime'] ?? '')) ?>"><?= !empty($au['collection_datetime']) ? e(format_date($au['collection_datetime'])) : '<span class="text-muted">—</span>' ?></td>
                                    <td data-sort-val="<?= (int)strtotime((string)$au['expiry_date']) ?>"><?= e(format_date($au['expiry_date'])) ?></td>
                                    <td class="text-end fw-semibold" data-sort-val="<?= e(number_format((float)$au['_price'], 2, '.', '')) ?>"><?= number_format($au['_price'], 0) ?></td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if (empty($availableUnits)): ?>
                                <tr><td colspan="9" class="text-center text-muted py-4">No available blood bags in stock. Donate or buy stock first.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- 3. OPTIONAL CONSUMABLES USED -->
            <div class="bbms-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                    <label class="fw-bold small mb-0"><i class="bi bi-box2-heart text-primary me-1"></i>3. Consumables Used (Optional — اگر کٹس یا بیگ استعمال ہوئے ہوں)</label>
                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" id="btnQiAutoCons">Fill 1x Kits</button>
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

            <!-- 4. Cross Match & Receiver Details -->
            <div class="bbms-card p-3 mb-3">
                <div class="fw-bold small mb-2">4. Cross Match &amp; Receiver Details</div>
                <div class="btn-group w-100 mb-3" role="group">
                    <input type="radio" class="btn-check" name="crossmatch_mode" id="xmCompat" value="compatible" checked>
                    <label class="btn btn-sm btn-outline-success fw-semibold" for="xmCompat">
                        <i class="bi bi-check2-circle me-1"></i>Cross Match Compatible
                    </label>
                    <input type="radio" class="btn-check" name="crossmatch_mode" id="xmWithout" value="without">
                    <label class="btn btn-sm btn-outline-warning fw-semibold text-dark" for="xmWithout">
                        <i class="bi bi-exclamation-circle me-1"></i>Without Cross Match
                    </label>
                </div>
                <div class="row g-2">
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
                        <input type="text" name="receiver_phone" id="qiRecvPhone" class="form-control form-control-sm" value="<?= e($preRecvPhone) ?>" placeholder="0300-...">
                    </div>
                </div>
            </div>

            <!-- 5. Billing & Payment -->
            <div class="bbms-card p-3">
                <div class="fw-bold small mb-2">5. Billing &amp; Payment (چارجز اور وصولی)</div>
                <div class="d-flex justify-content-between small mb-1"><span>Selected Bags:</span><strong id="sumCount">0</strong></div>
                <div class="d-flex justify-content-between small mb-2"><span>Estimated Rate:</span><strong id="sumSubtotal">0.00</strong></div>
                <div class="d-flex justify-content-between align-items-center border-top pt-2 mb-2">
                    <span class="fw-bold">Net / Bill Total (<?= e(setting('currency_symbol', 'PKR')) ?>):</span>
                    <input type="number" step="0.01" min="0" name="custom_total_amount" id="sumNet" class="form-control form-control-sm fw-bold text-end" style="width:140px;font-size:1.05rem;" value="0.00">
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6 col-sm-3">
                        <label class="form-label small mb-0">Discount</label>
                        <input type="number" step="0.01" min="0" name="discount_amount" id="inDiscount" class="form-control form-control-sm" value="" placeholder="0">
                    </div>
                    <div class="col-6 col-sm-3">
                        <label class="form-label small mb-0">Payment Method</label>
                        <select name="payment_method" id="inPayMethod" class="form-select form-select-sm" data-no-search="1">
                            <?php foreach ($paymentMethods as $pm):
                                $pmLabel = $pm['item_label'];
                                $pmText = (strcasecmp($pmLabel, 'Due') === 0) ? 'Due — Receivable (رقم لینی ہے)' : $pmLabel;
                            ?><option value="<?= e($pmLabel) ?>"><?= e($pmText) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-sm-3">
                        <label class="form-label small fw-semibold mb-1">Paid Amount</label>
                        <input type="number" step="0.01" min="0" name="paid_amount" id="inPaid" class="form-control form-control-sm fw-bold" value="0">
                    </div>
                    <div class="col-6 col-sm-3">
                        <label class="form-label small fw-semibold mb-1 text-danger">Due / Balance</label>
                        <input type="text" id="sumDue" class="form-control form-control-sm fw-bold text-danger bg-light" value="0.00" readonly>
                    </div>
                </div>
                <div class="row g-2 mb-2 bg-light border rounded p-2 mx-0">
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1" for="inRefBy">Ref By</label>
                        <input type="text" name="ref_by" id="inRefBy" class="form-control form-control-sm" placeholder="Dr / Referral (Optional)">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1 text-danger" for="inShareAmt">Share (دینے ہیں)</label>
                        <input type="number" step="0.01" min="0" name="share_amount" id="inShareAmt" class="form-control form-control-sm" value="0" placeholder="0">
                    </div>
                    <div class="col-12 text-muted" style="font-size:0.68rem;">
                        <i class="bi bi-lock me-1"></i>Private Khata only (hidden from Patient Report &amp; Bill). Cash deducts only when marked Paid later.
                    </div>
                </div>
                <div class="mb-3 p-2 rounded border border-primary-subtle bg-primary-subtle bg-opacity-10">
                    <label class="form-label small fw-semibold text-primary mb-1" for="qiBillParty">
                        <i class="bi bi-journal-text me-1"></i>Bill To / Party Khata (ادائیگی کس پارٹی کے کھاتے میں لکھنی ہے)
                    </label>
                    <select name="bill_party_hospital_id" id="qiBillParty" class="form-select form-select-sm" data-searchable="1">
                        <option value="0">Same as Patient / Hospital Above (Default)</option>
                        <option value="__custom__">+ Add New Party Khata (نئی پارٹی)</option>
                        <?php foreach ($hospitals as $hp):
                            if (strcasecmp(trim((string)$hp['hospital_name']), 'Pvt Hospital') === 0 || strcasecmp(trim((string)$hp['hospital_name']), 'Walk-In / Direct Patient Sale') === 0) continue;
                            $hpDueQ = (float)($hp['due_balance'] ?? 0);
                        ?>
                        <option value="<?= (int)$hp['id'] ?>"><?= e($hp['hospital_name']) ?> [<?= e($hp['hospital_code']) ?>]<?= $hpDueQ > 0 ? ' (Due: PKR ' . number_format($hpDueQ, 0) . ')' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <input type="text" name="custom_bill_party_name" id="qiCustomBillParty" class="form-control form-control-sm mt-1 d-none" placeholder="Enter Party Khata name (e.g. Jinnah B.B)">
                    <div class="text-muted mt-1" style="font-size:0.68rem;">Report par Patient &amp; Admitted Hospital show honge; Bill / Due select ki hui Party Khata mein jayega.</div>
                </div>
                <div class="alert alert-danger py-2 px-3 small fw-semibold d-none mb-2" id="qiCompatWarn"></div>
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

        <!-- RIGHT COLUMN: Live Operational Activity Bar + Recent Issues -->
        <div class="col-lg-4">
            <div class="bbms-card p-3 mb-3" id="qiLiveActivityCard">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold small"><i class="bi bi-activity text-danger me-1"></i>Live Activity &amp; History</span>
                    <a href="<?= e(url('pages/activity_history.php')) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" style="font-size:0.74rem;">
                        Full Search <i class="bi bi-arrow-right ms-1"></i>
                    </a>
                </div>
                <div class="input-group input-group-sm mb-2">
                    <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
                    <input type="text" id="qiActSearch" class="form-control" placeholder="Search stock, cash, due, edits, staff...">
                </div>
                <div class="d-flex flex-wrap gap-1 mb-2" id="qiActFilterPills">
                    <button type="button" class="btn btn-xs btn-dark py-0 px-2 qi-act-cat active" data-cat="" style="font-size:0.7rem;">All</button>
                    <button type="button" class="btn btn-xs btn-outline-success py-0 px-2 qi-act-cat" data-cat="stock_in" style="font-size:0.7rem;">Stock In</button>
                    <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2 qi-act-cat" data-cat="stock_out" style="font-size:0.7rem;">Out/Issue</button>
                    <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 qi-act-cat" data-cat="payments" style="font-size:0.7rem;">Cash/Due</button>
                    <button type="button" class="btn btn-xs btn-outline-danger py-0 px-2 qi-act-cat" data-cat="edits_deletes" style="font-size:0.7rem;">Edit/Del</button>
                    <button type="button" class="btn btn-xs btn-outline-warning text-dark py-0 px-2 qi-act-cat" data-cat="returns" style="font-size:0.7rem;">Returns</button>
                </div>
                <div id="qiActScrollList" style="max-height: 430px; overflow-y: auto; border-top: 1px solid #e5e7eb;">
                    <?php foreach ($liveActivityFeed as $act):
                        $actSearchParts = [
                            $act['action_title'], $act['ref'], $act['summary'], $act['actor'], $act['badge_label'],
                            $act['party_name'] ?? '', $act['party_sub'] ?? '', $act['pay_label'] ?? '',
                        ];
                        foreach ($act['unit_badges'] ?? [] as $ub) {
                            $actSearchParts[] = $ub['bg'] . ' ' . format_blood_group($ub['bg']);
                        }
                        foreach ($act['comp_badges'] ?? [] as $cb) {
                            $actSearchParts[] = $cb['label'];
                        }
                        $actSearchText = strtolower(implode(' ', $actSearchParts));
                    ?>
                    <div class="qi-act-row border-bottom py-2 px-1" data-cat="<?= e($act['category']) ?>" data-search="<?= e($actSearchText) ?>">
                        <div class="d-flex justify-content-between align-items-start gap-1">
                            <div class="d-flex flex-wrap align-items-center gap-1">
                                <span class="badge <?= e($act['badge_cls']) ?>" style="font-size:0.66rem;"><?= e($act['badge_label']) ?></span>
                                <?php if (!empty($act['party_name'])): ?>
                                    <span class="fw-bold text-dark" style="font-size:0.84rem;"><?= e($act['party_name']) ?></span>
                                    <?php if (!empty($act['party_sub'])): ?>
                                        <span class="text-muted" style="font-size:0.7rem;">(<?= e($act['party_sub']) ?>)</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="fw-bold text-dark" style="font-size:0.8rem;"><?= e($act['action_title']) ?></span>
                                <?php endif; ?>
                            </div>
                            <span class="text-muted text-nowrap" style="font-size:0.68rem;"><?= e(date('d/m h:i A', strtotime($act['created_at']))) ?></span>
                        </div>

                        <?php if (!empty($act['unit_badges']) || !empty($act['comp_badges']) || $act['amount_total'] !== null): ?>
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-1 mt-1">
                            <div class="d-flex flex-wrap align-items-center gap-1">
                                <?php if ((int)($act['qty'] ?? 0) > 0): ?>
                                    <span class="badge bg-light text-dark border fw-bold" style="font-size:0.68rem;"><?= (int)$act['qty'] ?> Unit<?= (int)$act['qty'] > 1 ? 's' : '' ?></span>
                                <?php endif; ?>
                                <?php foreach ($act['unit_badges'] ?? [] as $ub): ?>
                                    <?= blood_group_badge($ub['bg']) ?>
                                <?php endforeach; ?>
                                <?php foreach ($act['comp_badges'] ?? [] as $cb): ?>
                                    <span class="badge <?= e($cb['cls']) ?> fw-bold" style="font-size:0.68rem;"><?= e($cb['label']) ?></span>
                                <?php endforeach; ?>
                            </div>
                            <?php if ($act['amount_total'] !== null): ?>
                            <div class="d-flex align-items-center gap-1">
                                <span class="fw-bold text-dark" style="font-size:0.78rem;"><?= format_money($act['amount_total']) ?></span>
                                <?php if ((float)($act['amount_due'] ?? 0) > 0.009): ?>
                                    <span class="badge bg-warning text-dark" style="font-size:0.65rem;">Due <?= number_format((float)$act['amount_due'], 0) ?></span>
                                <?php elseif (!empty($act['pay_label'])): ?>
                                    <span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size:0.65rem;"><?= e($act['pay_label']) ?></span>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <?php if (empty($act['unit_badges']) && empty($act['comp_badges']) && !empty($act['summary'])): ?>
                        <div class="text-dark mt-1" style="font-size:0.74rem; line-height:1.3;">
                            <?= e($act['summary']) ?>
                        </div>
                        <?php endif; ?>

                        <div class="d-flex justify-content-between align-items-center mt-1" style="font-size:0.68rem;">
                            <span class="text-muted">
                                <?php if (!empty($act['ref'])): ?><code><?= e($act['ref']) ?></code> &bull; <?php endif; ?>
                                <?= e($act['actor']) ?>
                            </span>
                            <?php if (!empty($act['is_issue_link']) && (int)$act['record_id'] > 0): ?>
                            <span class="d-inline-flex gap-1">
                                <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$act['record_id'])) ?>" class="btn btn-sm btn-outline-dark py-0 px-1" style="font-size:0.66rem;" title="Open Bill"><i class="bi bi-receipt"></i> Bill</a>
                                <a href="<?= e(url('pages/issue_report.php?id=' . (int)$act['record_id'])) ?>" class="btn btn-sm btn-outline-danger py-0 px-1" style="font-size:0.66rem;" title="Open Report"><i class="bi bi-printer"></i> Report</a>
                            </span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php if (empty($liveActivityFeed)): ?>
                    <div class="text-center text-muted py-4 small">No operational activity recorded yet.</div>
                    <?php endif; ?>
                    <div id="qiActNoMatch" class="text-center text-muted py-3 small d-none">No matching activity in recent items. Use <strong>Full Search</strong> for older records.</div>
                </div>
            </div>

            <div class="bbms-card p-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold small"><i class="bi bi-clock-history me-1"></i>Recent Issues / Sales</span>
                    <a href="<?= e(url('pages/simple_reports.php?tab=due')) ?>" class="btn btn-sm btn-outline-warning text-dark py-0 px-2" style="font-size:0.75rem;">View Due Records</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 small">
                        <thead><tr><th>Issue #</th><th>Patient / Buyer</th><th>Bags</th><th>Bill / Due</th><th>Print</th></tr></thead>
                        <tbody>
                            <?php foreach ($recentIssues as $ri):
                                $riShare = (float)($ri['share_amount'] ?? 0);
                                $riSharePaid = !empty($ri['share_paid']);
                            ?>
                            <tr>
                                <td><code><?= e($ri['issue_code']) ?></code><div class="text-muted" style="font-size:0.7rem;"><?= e(format_date($ri['issue_datetime'])) ?></div></td>
                                <td>
                                    <?= e($ri['patient_name']) ?>
                                    <?php if (!empty($ri['ref_by']) || $riShare > 0): ?>
                                    <div class="text-muted" style="font-size:0.7rem;">
                                        <?= !empty($ri['ref_by']) ? 'Ref: ' . e($ri['ref_by']) : '' ?>
                                        <?= ($riShare > 0) ? ((!empty($ri['ref_by']) ? ' &bull; ' : '') . 'Share: ' . format_money($riShare) . ($riSharePaid ? ' <span class="text-success fw-semibold">✓ Paid</span>' : ' <span class="text-danger">(Unpaid)</span>')) : '' ?>
                                    </div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge bg-primary-subtle text-primary"><?= (int)$ri['qty'] ?></span></td>
                                <td>
                                    <?= format_money($ri['total_amount'] ?? 0) ?>
                                    <?php if ((float)($ri['balance_amount'] ?? 0) > 0): ?>
                                    <div><span class="badge bg-primary-subtle text-primary border border-primary-subtle">Due: <?= number_format((float)$ri['balance_amount'], 0) ?></span></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="d-flex gap-1">
                                        <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$ri['id'])) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" title="Print Bill"><i class="bi bi-receipt"></i></a>
                                        <a href="<?= e(url('pages/issue_report.php?id=' . (int)$ri['id'])) ?>" class="btn btn-sm btn-outline-danger py-0 px-2" title="Print Cross Match Report"><i class="bi bi-printer"></i></a>
                                        <?php if ($riShare > 0.009 && !$riSharePaid): ?>
                                        <button type="submit" form="qiPayShareForm<?= (int)$ri['id'] ?>" class="btn btn-sm btn-outline-success py-0 px-2 text-nowrap" title="Mark Share Paid in Cash">Pay Share</button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($recentIssues)): ?><tr><td colspan="5" class="text-center text-muted py-3">No blood issues recorded yet.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</form>

<?php foreach ($recentIssues as $ri):
    if ((float)($ri['share_amount'] ?? 0) > 0.009 && empty($ri['share_paid'])): ?>
<form method="post" id="qiPayShareForm<?= (int)$ri['id'] ?>" class="d-none" onsubmit="return confirm('Mark Share (<?= e(format_money($ri['share_amount'])) ?>) Paid in Cash for <?= e($ri['issue_code']) ?>?');">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="mark_issue_share_paid">
    <input type="hidden" name="issue_id" value="<?= (int)$ri['id'] ?>">
</form>
<?php endif; endforeach; ?>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const pmNew = document.getElementById("pmNew");
    const pmEx = document.getElementById("pmExisting");
    const newBox = document.getElementById("newPatFields");
    const exBox = document.getElementById("existingPatFields");
    const newDiagWrap = document.getElementById("newPatDiagWrap");
    const newKhataWrap = document.getElementById("newPatKhataWrap");
    const newPatName = document.getElementById("qiNewPatName");
    const newPatAge = document.getElementById("qiNewPatAge");
    const newPatGender = document.getElementById("qiNewPatGender");
    const patBg = document.getElementById("newPatBg");
    const docInput = document.getElementById("qiDoctorIn");
    const newDiag = document.getElementById("qiNewDiag");
    const recvPhone = document.getElementById("qiRecvPhone");
    const existingPatSel = document.getElementById("qiExistingPat");
    const hospSel = document.getElementById("qiHospitalSelect");
    const hospCustom = document.getElementById("qiCustomHospital");
    const hospCustomWrap = document.getElementById("qiCustomHospWrap");
    const btnQuickHosp = document.getElementById("btnQuickSaveHosp");
    const btnQuickPat = document.getElementById("btnQuickSavePatient");
    const bgFilter = document.getElementById("filterBagBg");
    const compFilter = document.getElementById("filterBagComp");
    const txtFilter = document.getElementById("filterBagTxt");
    const needCompSel = document.getElementById("qiNeedComp");
    let wasAutoFilled = false;

    function setHospitalByIdOrName(hospIdStr, hospNameStr) {
        if (!hospSel) return;
        let matched = false;
        if (hospIdStr && parseInt(hospIdStr, 10) > 0) {
            for (const o of hospSel.options) {
                if (o.value === String(hospIdStr)) { hospSel.value = o.value; matched = true; break; }
            }
        }
        if (!matched && hospNameStr && hospNameStr.toLowerCase() !== "pvt hospital" && hospNameStr.toLowerCase() !== "walk-in / direct counter") {
            hospSel.value = "__custom__";
            if (hospCustom) hospCustom.value = hospNameStr;
        } else if (!matched) {
            hospSel.value = "0";
            if (hospCustom) hospCustom.value = "";
        }
        hospSel.dispatchEvent(new Event("bbms:sync"));
        syncHospInput();
    }

    function filterBags() {
        if (!bgFilter || !txtFilter) return;
        const bg = bgFilter.value;
        const compMode = compFilter ? compFilter.value : "all";
        const q = txtFilter.value.trim().toLowerCase();
        document.querySelectorAll("#availBagsTable tr.bag-row").forEach(function(tr){
            const rowBg = tr.getAttribute("data-bg") || "";
            const isFfp = tr.getAttribute("data-is-ffp") === "1";
            let okBg = true;
            if (bg === "FFP") {
                okBg = isFfp || rowBg === "FFP";
            } else if (bg !== "") {
                if (compMode === "ffp") {
                    okBg = isFfp || rowBg === "FFP";
                } else if (compMode === "all") {
                    okBg = (rowBg === bg || isFfp || rowBg === "FFP");
                } else {
                    okBg = (!isFfp && rowBg === bg);
                }
            }
            let okComp = true;
            if (compMode === "ffp") okComp = isFfp || rowBg === "FFP";
            else if (compMode === "blood") okComp = !isFfp && rowBg !== "FFP";
            const okTxt = !q || (tr.getAttribute("data-search") || "").indexOf(q) !== -1;
            tr.style.display = (okBg && okComp && okTxt) ? "" : "none";
        });
    }

    function syncNeedProductFilter() {
        const mode = needCompSel ? needCompSel.value : "blood";
        const curPatBg = patBg ? patBg.value : "";
        if (mode === "ffp") {
            if (bgFilter) bgFilter.value = "FFP";
            if (compFilter) compFilter.value = "ffp";
        } else if (mode === "all") {
            if (bgFilter) bgFilter.value = curPatBg;
            if (compFilter) compFilter.value = "all";
        } else {
            if (bgFilter) bgFilter.value = curPatBg;
            if (compFilter) compFilter.value = curPatBg ? "blood" : "all";
        }
        filterBags();
    }

    function fillExistingPatientPreview() {
        const banner = document.getElementById("qiPartyKhataBanner");
        const isEx = pmEx && pmEx.checked;
        if (!existingPatSel || !existingPatSel.value) {
            if (banner) banner.classList.add("d-none");
            if (isEx) {
                if (newBox) newBox.classList.add("d-none");
                if (newDiagWrap) newDiagWrap.classList.add("d-none");
                if (newPatName) newPatName.required = false;
            }
            return;
        }
        const opt = existingPatSel.options[existingPatSel.selectedIndex];
        if (!opt) return;
        const pType = opt.getAttribute("data-type") || "";
        const bg = opt.getAttribute("data-bg") || "";
        if (pType === "hospital") {
            if (needCompSel) needCompSel.value = "all";
            if (bgFilter) bgFilter.value = "";
            if (compFilter) compFilter.value = "all";
            filterBags();
        } else if (bg && document.querySelectorAll(".bag-chk:checked").length === 0) {
            if (patBg) patBg.value = bg;
            syncNeedProductFilter();
        }
        if (banner) {
            document.getElementById("qiPreviewTitle").textContent = opt.getAttribute("data-name") || "";
            document.getElementById("qiKhataCode").textContent = opt.getAttribute("data-code") || "";
            const dueVal = parseFloat(opt.getAttribute("data-due") || "0");
            document.getElementById("qiKhataDue").textContent = "PKR " + dueVal.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
            document.getElementById("qiKhataLink").href = opt.getAttribute("data-khata") || "#";
            banner.classList.remove("d-none");
        }
        const hospId = opt.getAttribute("data-hosp") || "";
        const hospName = opt.getAttribute("data-hosp-name") || "";
        if (hospId && parseInt(hospId, 10) > 0) {
            setHospitalByIdOrName(hospId, hospName);
        } else {
            setHospitalByIdOrName("0", "Pvt Hospital");
        }
        if (pType === "patient") {
            if (newBox) newBox.classList.remove("d-none");
            if (newDiagWrap) newDiagWrap.classList.remove("d-none");
            if (newPatName) {
                newPatName.value = opt.getAttribute("data-name") || "";
                newPatName.required = true;
            }
            if (newPatAge) newPatAge.value = opt.getAttribute("data-age") || "";
            if (newPatGender) newPatGender.value = opt.getAttribute("data-gender") || "Male";
            if (patBg) patBg.value = bg || "";
            if (docInput) docInput.value = opt.getAttribute("data-doctor") || "Attending Physician";
            if (newDiag) newDiag.value = opt.getAttribute("data-diag") || "";
            if (recvPhone && !recvPhone.value && opt.getAttribute("data-phone")) recvPhone.value = opt.getAttribute("data-phone");
            wasAutoFilled = true;
        } else {
            if (newBox) newBox.classList.add("d-none");
            if (newDiagWrap) newDiagWrap.classList.add("d-none");
            if (newPatName) newPatName.required = false;
        }
    }

    function syncPatMode() {
        const isEx = pmEx && pmEx.checked;
        if (exBox) exBox.classList.toggle("d-none", !isEx);
        if (newKhataWrap) newKhataWrap.classList.toggle("d-none", isEx);
        if (existingPatSel) existingPatSel.required = isEx;
        if (isEx) {
            fillExistingPatientPreview();
        } else {
            if (newBox) newBox.classList.remove("d-none");
            if (newDiagWrap) newDiagWrap.classList.remove("d-none");
            if (newPatName) newPatName.required = true;
            if (wasAutoFilled) {
                if (newPatName) newPatName.value = "";
                if (newPatAge) newPatAge.value = "";
                if (newPatGender) newPatGender.value = "Male";
                if (patBg) patBg.value = "";
                if (newDiag) newDiag.value = "";
                setHospitalByIdOrName("0", "Pvt Hospital");
                if (docInput) docInput.value = "Attending Physician";
                wasAutoFilled = false;
            }
        }
    }
    [pmNew, pmEx].forEach(el => { if (el) el.addEventListener("change", syncPatMode); });
    if (existingPatSel) existingPatSel.addEventListener("change", fillExistingPatientPreview);
    syncPatMode();

    function syncHospInput() {
        const isCustom = hospSel && hospSel.value === "__custom__";
        const hospSelWrap = document.getElementById("qiHospitalSelectWrap");
        if (hospSelWrap) hospSelWrap.classList.toggle("d-none", isCustom);
        if (hospCustomWrap) hospCustomWrap.classList.toggle("d-none", !isCustom);
        if (hospCustom) {
            hospCustom.required = isCustom;
            if (!isCustom) hospCustom.value = "";
        }
    }
    const btnCancelCustomHosp = document.getElementById("btnCancelCustomHosp");
    if (btnCancelCustomHosp && hospSel) {
        btnCancelCustomHosp.addEventListener("click", function(){
            hospSel.value = "0";
            hospSel.dispatchEvent(new Event("bbms:sync"));
            syncHospInput();
        });
    }
    if (hospSel) {
        hospSel.addEventListener("change", function(){
            syncHospInput();
            if (this.value === "__custom__" && hospCustom) {
                setTimeout(function(){ hospCustom.focus(); }, 0);
            }
        });
    }
    if (btnQuickHosp) {
        btnQuickHosp.addEventListener("click", async function(){
            const hName = (hospCustom ? hospCustom.value : "").trim();
            if (!hName) { if (hospCustom) hospCustom.focus(); return; }
            const origHtml = btnQuickHosp.innerHTML;
            btnQuickHosp.disabled = true;
            btnQuickHosp.textContent = "Saving...";
            try {
                const csrfInp = document.querySelector("#quickIssueForm input[name=\"csrf_token\"]");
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

    if (btnQuickPat) {
        btnQuickPat.addEventListener("click", async function(){
            const pName = newPatName ? newPatName.value.trim() : "";
            let pBg = patBg ? patBg.value.trim() : "";
            if (!pBg) {
                const firstChk = document.querySelector(".bag-chk:checked");
                if (firstChk) pBg = firstChk.getAttribute("data-bg") || "O+";
            }
            if (!pName) { if (newPatName) newPatName.focus(); if (window.bbmsToast) window.bbmsToast("warning", "Please enter Patient Full Name first."); return; }
            if (!pBg) { if (patBg) patBg.focus(); if (window.bbmsToast) window.bbmsToast("warning", "Please select Patient Blood Group."); return; }
            const origHtml = btnQuickPat.innerHTML;
            btnQuickPat.disabled = true;
            btnQuickPat.textContent = "Saving...";
            try {
                const csrfInp = document.querySelector("#quickIssueForm input[name=\"csrf_token\"]");
                const linkChk = document.getElementById("chkLinkKhata");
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
                fd.append("receiver_phone", recvPhone ? recvPhone.value : "");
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
                let opt = existingPatSel ? existingPatSel.querySelector("option[value=\"" + valKey + "\"]") : null;
                if (existingPatSel && !opt) {
                    opt = document.createElement("option");
                    opt.value = valKey;
                    const patOptGroup = existingPatSel.querySelector("optgroup");
                    if (patOptGroup) patOptGroup.insertBefore(opt, patOptGroup.firstChild);
                    else existingPatSel.appendChild(opt);
                }
                if (opt) {
                    const ageTxt = pt.age_years ? (pt.age_years + " Y / " + pt.gender) : pt.gender;
                    opt.setAttribute("data-type", "patient");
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
                    opt.setAttribute("data-due", String((pt.due_balance || 0).toFixed ? (pt.due_balance || 0).toFixed(2) : pt.due_balance || "0.00"));
                    opt.setAttribute("data-khata", "party_ledger.php?mode=patient");
                    opt.textContent = pt.full_name + " [" + pt.patient_code + "] • " + (pt.blood_group_label || pt.blood_group) + " (" + ageTxt + ")" + (pt.hospital_name ? " • " + pt.hospital_name : "");
                    existingPatSel.value = valKey;
                    existingPatSel.dispatchEvent(new Event("bbms:sync"));
                }
                if (pmEx) {
                    pmEx.checked = true;
                    syncPatMode();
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

    const pickerWrap = document.getElementById("qiStockPickerWrap");
    const btnTogglePicker = document.getElementById("btnToggleStockPicker");
    if (btnTogglePicker && pickerWrap) {
        btnTogglePicker.addEventListener("click", function(){
            const isHidden = pickerWrap.classList.toggle("d-none");
            this.innerHTML = "<i class=\"bi bi-list-check me-1\"></i>" + (isHidden ? "Pick / Add More Bags from Stock" : "Hide Stock Bag Picker");
        });
    }

    if (bgFilter) bgFilter.addEventListener("change", filterBags);
    if (compFilter) compFilter.addEventListener("change", filterBags);
    if (txtFilter) txtFilter.addEventListener("input", filterBags);
    if (needCompSel) needCompSel.addEventListener("change", syncNeedProductFilter);
    const btnQiPickQty = document.getElementById("btnQiPickQty");
    if (btnQiPickQty) {
        btnQiPickQty.addEventListener("click", function(){
            const n = Math.max(1, parseInt((document.getElementById("qiQuickQty") || {}).value || "1", 10));
            let picked = 0;
            document.querySelectorAll("#availBagsTable tr.bag-row").forEach(function(tr){
                const cb = tr.querySelector(".bag-chk");
                if (!cb) return;
                if (tr.style.display !== "none" && !cb.checked && picked < n) {
                    cb.checked = true;
                    tr.classList.add("table-primary");
                    picked++;
                }
            });
            if (picked > 0) {
                netEdited = false;
                recalcTotals();
                syncSelectedBagsDetails();
            }
        });
    }
    if (bgFilter && bgFilter.value) {
        const hasMatch = Array.from(document.querySelectorAll("#availBagsTable tr.bag-row")).some(tr => tr.getAttribute("data-bg") === bgFilter.value);
        if (hasMatch) syncNeedProductFilter();
        else bgFilter.value = "";
    }
    if (patBg) {
        patBg.addEventListener("change", function(){
            if (this.value) {
                this.dataset.manual = "1";
            } else {
                delete this.dataset.manual;
            }
            syncNeedProductFilter();
        });
    }

    const btnAutoCons = document.getElementById("btnQiAutoCons");
    if (btnAutoCons) {
        btnAutoCons.addEventListener("click", function(){
            document.querySelectorAll(".cons-qty-in").forEach(inp => {
                const avail = parseInt(inp.getAttribute("data-avail") || "0", 10);
                inp.value = avail > 0 ? "1" : "0";
            });
        });
    }

    const discEl = document.getElementById("inDiscount");
    const netEl = document.getElementById("sumNet");
    const paidEl = document.getElementById("inPaid");
    const dueEl = document.getElementById("sumDue");
    const payMethodEl = document.getElementById("inPayMethod");
    let paidEdited = false;
    let netEdited = false;
    function getPayableTotal() {
        const bill = Math.max(0, parseFloat(netEl.value || "0"));
        const disc = Math.max(0, parseFloat(discEl.value || "0"));
        return Math.max(0, bill - disc);
    }
    paidEl.addEventListener("input", function(){ paidEdited = true; updateDue(); });
    function syncPayableFromInputs() {
        const payable = getPayableTotal();
        const isDue = payMethodEl.value.toLowerCase().indexOf("due") !== -1;
        if (isDue) paidEl.value = "0.00";
        else if (!paidEdited) paidEl.value = payable.toFixed(2);
        updateDue();
    }
    netEl.addEventListener("input", function(){
        netEdited = true;
        syncPayableFromInputs();
    });

    function updateDue() {
        const net = getPayableTotal();
        const paid = Math.max(0, Math.min(net, parseFloat(paidEl.value || "0")));
        dueEl.value = Math.max(0, net - paid).toFixed(2);
    }

    function recalcTotals() {
        let count = 0, sub = 0;
        document.querySelectorAll(".bag-chk:checked").forEach(function(cb){
            count++;
            sub += parseFloat(cb.getAttribute("data-price") || "0");
        });
        document.getElementById("sumCount").textContent = count;
        document.getElementById("sumSubtotal").textContent = sub.toFixed(2);
        if (!netEdited) netEl.value = sub.toFixed(2);
        const payable = getPayableTotal();
        const isDue = payMethodEl.value.toLowerCase().indexOf("due") !== -1;
        if (isDue) {
            paidEl.value = "0.00";
            paidEl.readOnly = true;
        } else {
            paidEl.readOnly = false;
            if (!paidEdited) paidEl.value = payable.toFixed(2);
        }
        updateDue();
    }

    const bgChoices = ' . json_encode(array_map(fn($bg) => ['val' => $bg, 'label' => format_blood_group($bg)], array_merge($bloodGroups, ['FFP']))) . ';
    const sexChoices = [
        {val: "Male", label: "Male"},
        {val: "Female", label: "Female"},
        {val: "Other", label: "Other"}
    ];
    const compChoices = [
        {val: "F.W.B", label: "Whole Blood (F.W.B)"},
        {val: "PCV", label: "PCV (Packed Cell)"},
        {val: "FFP", label: "FFP (Plasma)"},
        {val: "PLT", label: "Platelets (PLT)"},
        {val: "Other", label: "Other"}
    ];
    const detailWrap = document.getElementById("selectedBagsDetailWrap");
    const detailList = document.getElementById("selectedBagsDetailList");
    const bagDrafts = {};
    function saveCurrentDrafts() {
        if (!detailList) return;
        detailList.querySelectorAll("[data-unit-card]").forEach(function(card){
            const uid = card.getAttribute("data-unit-card");
            bagDrafts[uid] = {
                donor_name: (card.querySelector(".ov-donor-name") || {}).value || "",
                donor_age: (card.querySelector(".ov-donor-age") || {}).value || "",
                donor_sex: (card.querySelector(".ov-donor-sex") || {}).value || "Male",
                donor_bg: (card.querySelector(".ov-donor-bg") || {}).value || "",
                component_label: (card.querySelector(".ov-comp-code") || {}).value || "F.W.B",
                volume_ml: (card.querySelector(".ov-vol-ml") || {}).value || "",
                bag_no: (card.querySelector(".ov-bag-no") || {}).value || ""
            };
        });
    }
    function syncSelectedBagsDetails() {
        if (!detailWrap || !detailList) return;
        saveCurrentDrafts();
        const checked = Array.from(document.querySelectorAll(".bag-chk:checked"));
        if (patBg && !patBg.dataset.manual && !wasAutoFilled) {
            let firstBg = "";
            for (const cb of checked) {
                const bg = cb.getAttribute("data-bg") || "";
                if (bg && bg !== "FFP") { firstBg = bg; break; }
            }
            patBg.value = firstBg;
        }
        const copyDonorBar = document.getElementById("qiCopyDonorBar");
        if (copyDonorBar) copyDonorBar.classList.toggle("d-none", checked.length < 2);
        detailWrap.classList.toggle("d-none", checked.length === 0);
        detailList.innerHTML = "";
        checked.forEach(function(cb, idx){
            const uid = cb.value;
            const draft = bagDrafts[uid] || {};
            const comp = cb.getAttribute("data-comp") || "WB";
            const defaultComp = (comp === "RBC" || comp === "PRBC") ? "PCV" : (comp === "FFP" || comp === "PLS" ? "FFP" : (comp === "PLT" ? "PLT" : "F.W.B"));
            const dName = (draft.donor_name !== undefined) ? draft.donor_name : (cb.getAttribute("data-donor-name") || "");
            const dAge = (draft.donor_age !== undefined) ? draft.donor_age : (cb.getAttribute("data-donor-age") || "");
            const dSex = (draft.donor_sex !== undefined && draft.donor_sex !== "") ? draft.donor_sex : ((cb.getAttribute("data-donor-sex") || "") || "Male");
            const dBg = (draft.donor_bg !== undefined && draft.donor_bg !== "") ? draft.donor_bg : (cb.getAttribute("data-bg") || "");
            const dComp = (draft.component_label !== undefined && draft.component_label !== "") ? draft.component_label : defaultComp;
            const dVol = (draft.volume_ml !== undefined) ? draft.volume_ml : "";
            const dBag = (draft.bag_no !== undefined) ? draft.bag_no : (cb.getAttribute("data-bagno") || "");

            const card = document.createElement("div");
            card.className = "border rounded bg-light-subtle p-2";
            card.setAttribute("data-unit-card", uid);

            const hdr = document.createElement("div");
            hdr.className = "d-flex justify-content-between align-items-center mb-2";
            const badge = document.createElement("span");
            badge.className = "badge bg-dark";
            badge.textContent = "Donor / Bag #" + (idx + 1) + " (" + comp + ")";
            const rmBtn = document.createElement("button");
            rmBtn.type = "button";
            rmBtn.className = "btn btn-sm btn-outline-danger py-0 px-2";
            rmBtn.innerHTML = "<i class=\"bi bi-x-lg\"></i> Remove";
            rmBtn.addEventListener("click", function(){
                cb.checked = false;
                const tr = cb.closest("tr");
                if (tr) tr.classList.remove("table-primary");
                netEdited = false;
                recalcTotals();
                syncSelectedBagsDetails();
            });
            hdr.appendChild(badge);
            hdr.appendChild(rmBtn);
            card.appendChild(hdr);

            const row = document.createElement("div");
            row.className = "row g-2";

            function mkLabel(lbl, isReq) {
                const l = document.createElement("label");
                l.className = "form-label small mb-0 text-muted";
                l.style.fontSize = "0.72rem";
                l.textContent = lbl;
                if (isReq) {
                    const star = document.createElement("span");
                    star.className = "text-danger fw-bold ms-1";
                    star.textContent = "*";
                    l.appendChild(star);
                }
                return l;
            }
            function mkInput(colCls, lbl, name, cls, val, ph, inputType, isReq) {
                const col = document.createElement("div");
                col.className = colCls;
                const inp = document.createElement("input");
                inp.type = inputType || "text";
                if (inputType === "number") { inp.min = "0"; inp.max = "1000"; }
                inp.name = name;
                inp.className = "form-control form-control-sm " + cls;
                inp.value = val;
                inp.placeholder = ph;
                if (isReq) inp.required = true;
                col.appendChild(mkLabel(lbl, isReq));
                col.appendChild(inp);
                return col;
            }
            function mkSelect(colCls, lbl, name, cls, choices, curVal, noSearch, isReq) {
                const col = document.createElement("div");
                col.className = colCls;
                const sel = document.createElement("select");
                sel.name = name;
                sel.className = "form-select form-select-sm " + cls;
                if (noSearch) sel.setAttribute("data-no-search", "1");
                if (isReq) sel.required = true;
                const hasMatch = choices.some(function(o){ return o.val === curVal; });
                if (isReq && !hasMatch) {
                    const blank = document.createElement("option");
                    blank.value = "";
                    blank.textContent = "-- Select --";
                    blank.selected = true;
                    sel.appendChild(blank);
                }
                choices.forEach(function(optData){
                    const opt = document.createElement("option");
                    opt.value = optData.val;
                    opt.textContent = optData.label;
                    if (optData.val === curVal) opt.selected = true;
                    sel.appendChild(opt);
                });
                col.appendChild(mkLabel(lbl, isReq));
                col.appendChild(sel);
                return col;
            }

            row.appendChild(mkInput("col-12 col-md-5", "Donor Name", "donor_name_override[" + uid + "]", "ov-donor-name", dName, "Enter donor name", "text", true));
            row.appendChild(mkInput("col-4 col-md-2", "Age (Years)", "donor_age_override[" + uid + "]", "ov-donor-age", dAge, "28", "number", false));
            row.appendChild(mkSelect("col-4 col-md-2", "Sex", "donor_sex_override[" + uid + "]", "ov-donor-sex", sexChoices, dSex, true, false));
            row.appendChild(mkSelect("col-4 col-md-3", "Blood Group", "donor_bg_override[" + uid + "]", "ov-donor-bg", bgChoices, dBg, false, true));

            row.appendChild(mkSelect("col-12 col-md-4", "Type / Component", "component_override[" + uid + "]", "ov-comp-code", compChoices, dComp, true, true));
            row.appendChild(mkInput("col-6 col-md-2", "Issue Qty (mL)", "volume_ml_override[" + uid + "]", "ov-vol-ml", dVol, "Blank = 1 Pint", "number", false));
            const stockBagWrap = document.createElement("div");
            stockBagWrap.className = "col-6 col-md-3";
            const stockBagLbl = document.createElement("label");
            stockBagLbl.className = "form-label small fw-semibold mb-1 text-muted";
            stockBagLbl.textContent = "Stock Bag # (Fixed)";
            const stockBagInp = document.createElement("input");
            stockBagInp.type = "text";
            stockBagInp.className = "form-control form-control-sm bg-light fw-semibold text-muted";
            stockBagInp.value = cb.getAttribute("data-bag") || "";
            stockBagInp.readOnly = true;
            stockBagInp.tabIndex = -1;
            stockBagWrap.appendChild(stockBagLbl);
            stockBagWrap.appendChild(stockBagInp);
            row.appendChild(stockBagWrap);
            row.appendChild(mkInput("col-12 col-md-3", "Issued / Report Bag #", "bag_no_override[" + uid + "]", "ov-bag-no", dBag, "Enter bag #", "text", true));

            card.appendChild(row);
            detailList.appendChild(card);
        });
    }

    const btnCopyDonorAll = document.getElementById("btnQiCopyDonorAll");
    if (btnCopyDonorAll && detailList) {
        btnCopyDonorAll.addEventListener("click", function(){
            const cards = detailList.querySelectorAll("[data-unit-card]");
            if (cards.length < 2) return;
            const first = cards[0];
            const dName = (first.querySelector(".ov-donor-name") || {}).value || "";
            const dAge = (first.querySelector(".ov-donor-age") || {}).value || "";
            const dSex = (first.querySelector(".ov-donor-sex") || {}).value || "Male";
            for (let i = 1; i < cards.length; i++) {
                const nIn = cards[i].querySelector(".ov-donor-name");
                const aIn = cards[i].querySelector(".ov-donor-age");
                const sIn = cards[i].querySelector(".ov-donor-sex");
                if (nIn && !nIn.value.trim()) nIn.value = dName;
                if (aIn && !aIn.value.trim()) aIn.value = dAge;
                if (sIn) sIn.value = dSex;
            }
        });
    }
    payMethodEl.addEventListener("change", function(){
        paidEdited = false;
        recalcTotals();
    });
    document.getElementById("availBagsTable").addEventListener("change", function(e){
        if (e.target.classList.contains("bag-chk")) {
            const tr = e.target.closest("tr");
            if (tr) tr.classList.toggle("table-primary", e.target.checked);
            netEdited = false;
            recalcTotals();
            syncSelectedBagsDetails();
        }
    });
    discEl.addEventListener("input", syncPayableFromInputs);

    document.getElementById("availBagsTable").addEventListener("click", function(e){
        const tr = e.target.closest("tr.bag-row");
        if (!tr || e.target.tagName === "INPUT") return;
        const cb = tr.querySelector(".bag-chk");
        if (cb) {
            cb.checked = !cb.checked;
            tr.classList.toggle("table-primary", cb.checked);
            netEdited = false;
            recalcTotals();
            syncSelectedBagsDetails();
        }
    });

    if (document.querySelector(".bag-chk:checked")) {
        recalcTotals();
    }
    syncSelectedBagsDetails();

    // Live Activity & History Bar filtering
    var actSearch = document.getElementById("qiActSearch");
    var actCatBtns = document.querySelectorAll(".qi-act-cat");
    var actNoMatch = document.getElementById("qiActNoMatch");
    var activeActCat = "";
    function filterQuickIssueActivity() {
        var q = actSearch ? actSearch.value.trim().toLowerCase() : "";
        var visible = 0;
        document.querySelectorAll("#qiActScrollList .qi-act-row").forEach(function (row) {
            var catOk = !activeActCat || row.getAttribute("data-cat") === activeActCat;
            var txtOk = !q || (row.getAttribute("data-search") || "").indexOf(q) !== -1;
            var show = catOk && txtOk;
            row.classList.toggle("d-none", !show);
            if (show) visible++;
        });
        if (actNoMatch) {
            var hasRows = document.querySelectorAll("#qiActScrollList .qi-act-row").length > 0;
            actNoMatch.classList.toggle("d-none", !(hasRows && visible === 0));
        }
    }
    if (actSearch) {
        actSearch.addEventListener("input", filterQuickIssueActivity);
    }
    actCatBtns.forEach(function (btn) {
        btn.addEventListener("click", function () {
            activeActCat = this.getAttribute("data-cat") || "";
            actCatBtns.forEach(function (b) { b.classList.remove("active", "fw-bold"); });
            this.classList.add("active", "fw-bold");
            filterQuickIssueActivity();
        });
    });

    const qiBillPartySel = document.getElementById("qiBillParty");
    const qiCustomBillInp = document.getElementById("qiCustomBillParty");
    if (qiBillPartySel && qiCustomBillInp) {
        qiBillPartySel.addEventListener("change", function(){
            const isCust = this.value === "__custom__";
            qiCustomBillInp.classList.toggle("d-none", !isCust);
            if (isCust) qiCustomBillInp.focus();
        });
    }
    const qiCompatMap = ' . json_encode(bbms_compatibility_map()) . ';
    const qiCompatWarn = document.getElementById("qiCompatWarn");
    const qiSubmitBtns = Array.from(document.querySelectorAll("#quickIssueForm button[type=\"submit\"]"));
    const qiForm = document.getElementById("quickIssueForm");
    const qiNewPatBgSel = document.getElementById("newPatBg");
    const qiExistingSel = document.getElementById("qiExistingPat");
    const qiPmEx = document.getElementById("pmExisting");
    const qiPmBulk = document.getElementById("pmBulk");
    const qiDetailList = document.getElementById("qiSelectedUnitsList");
    function getQiPatientBg() {
        if (qiPmBulk && qiPmBulk.checked) return "";
        if (qiPmEx && qiPmEx.checked && qiExistingSel && qiExistingSel.value) {
            if (qiExistingSel.value.indexOf("H:") === 0) return "";
            const opt = qiExistingSel.options[qiExistingSel.selectedIndex];
            return opt ? (opt.getAttribute("data-bg") || "") : "";
        }
        return qiNewPatBgSel ? qiNewPatBgSel.value : "";
    }
    function checkQiCompat() {
        if (typeof window.bbmsValidateBloodCompat !== "function") return true;
        const pBg = getQiPatientBg();
        const items = [];
        document.querySelectorAll(".bag-chk:checked").forEach(function(cb, idx){
            const uid = cb.value;
            const ovSel = qiDetailList ? qiDetailList.querySelector("select[name=\"donor_bg_override[" + uid + "]\"]") : null;
            const effBg = (ovSel && ovSel.value) ? ovSel.value : (cb.getAttribute("data-bg") || "");
            const bagLbl = cb.getAttribute("data-bagno") || ("Unit #" + (idx + 1));
            items.push({ label: "Bag " + bagLbl, bg: effBg });
        });
        return window.bbmsValidateBloodCompat(qiCompatMap, pBg, items, qiCompatWarn, qiSubmitBtns);
    }
    if (qiNewPatBgSel) qiNewPatBgSel.addEventListener("change", checkQiCompat);
    if (qiExistingSel) qiExistingSel.addEventListener("change", checkQiCompat);
    document.querySelectorAll("input[name=\"patient_mode\"]").forEach(function(r){ r.addEventListener("change", checkQiCompat); });
    document.getElementById("availBagsTable").addEventListener("change", function(e){
        if (e.target && e.target.classList.contains("bag-chk")) checkQiCompat();
    });
    document.getElementById("availBagsTable").addEventListener("click", function(){ setTimeout(checkQiCompat, 10); });
    if (qiDetailList) {
        qiDetailList.addEventListener("change", function(e){
            if (e.target && e.target.classList.contains("ov-donor-bg")) checkQiCompat();
        });
    }
    if (qiForm) {
        qiForm.addEventListener("submit", function(e){
            if (!checkQiCompat()) e.preventDefault();
        });
    }
    checkQiCompat();
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
