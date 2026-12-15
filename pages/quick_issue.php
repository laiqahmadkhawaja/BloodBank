<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('issues.view');

bbms_simple_defaults_ensure();
bbms_ensure_issue_donor_overrides_table();
$bloodGroups = get_blood_groups();
$paymentMethods = get_lookups('payment_method');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    require_perm('issues.issue');
    $uid = (int)current_user()['id'];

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

    $subToken = $_POST['sub_token'] ?? '';
    if (!consume_submission_token('quick_issue', $subToken)) {
        set_flash('warning', 'Duplicate issue submission blocked.');
        redirect('pages/quick_issue.php');
    }

    try {
        $res = bbms_execute_quick_issue($_POST, $uid, $bloodGroups);
        $dueText = $res['balance'] > 0 ? ' | Due Balance: ' . format_money($res['balance']) : '';
        set_flash('success', "Issued {$res['qty']} blood bag(s) ({$res['issue_code']}, {$res['xm_label']})! Stock updated (-{$res['qty']}){$dueText}.");
        $submitAction = $_POST['submit_action'] ?? 'issue_report';
        if ($submitAction === 'issue_bill') {
            redirect('pages/issue_bill.php?id=' . $res['issue_id']);
        } elseif ($submitAction === 'issue_report') {
            redirect('pages/issue_report.php?id=' . $res['issue_id']);
        }
        redirect('pages/quick_issue.php?issued_id=' . $res['issue_id']);
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
        redirect('pages/quick_issue.php');
    }
}

$formData = bbms_load_issue_form_data();
$availableUnits = $formData['availableUnits'];
$patients = $formData['patients'];
$hospitals = $formData['hospitals'];
$recentIssues = $formData['recentIssues'];
$initMode = in_array($_GET['mode'] ?? '', ['new', 'existing'], true) ? $_GET['mode'] : 'new';
$preselectParty = trim((string)($_GET['party'] ?? ''));
$preselectUnitId = max(0, (int)($_GET['unit_id'] ?? 0));
$openAddParty = !empty($_GET['add_party']);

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
$prePatAge = $linkedRequest ? (int)($linkedRequest['pat_age'] ?: 32) : 32;
$prePatGender = $linkedRequest ? (string)($linkedRequest['pat_gender'] ?: 'Male') : 'Male';
$prePatBg = $linkedRequest ? (string)$linkedRequest['blood_group'] : '';
$preHospId = $linkedRequest ? (int)$linkedRequest['hospital_id'] : 0;
$preDoctor = $linkedRequest ? ((string)$linkedRequest['doctor_name'] ?: 'Attending Physician') : 'Attending Physician';
$preDiag = $linkedRequest ? (string)($linkedRequest['clinical_indication'] ?: '') : '';
$preRemarks = $linkedRequest ? (string)($linkedRequest['remarks'] ?: '') : '';
$preRecvPhone = $linkedRequest ? (string)($linkedRequest['pat_phone'] ?: '') : '';

$page_title = 'Patient Issue & Cross Match Report';
$page_subtitle = 'مریض انٹری اور کراس میچ رپورٹ — Issue blood for a patient, enter/edit donor & bag details, and print Report + Consent';
$page_actions = '<div class="d-flex flex-wrap gap-2"><a href="' . e(url('pages/direct_donor_issue.php')) . '" class="btn btn-sm btn-outline-danger"><i class="bi bi-droplet-half me-1"></i>Replacement Bleed &amp; Issue</a><a href="' . e(url('pages/bulk_sale.php')) . '" class="btn btn-sm btn-outline-dark"><i class="bi bi-truck me-1"></i>Bulk Stock Out / Party Sale &rarr;</a></div>';
$breadcrumbs = [['label' => 'Patient Issue & Report']];
include __DIR__ . '/../includes/layout_start.php';
?>

<?php $justIssuedId = (int)($_GET['issued_id'] ?? 0); ?>
<?php if ($justIssuedId > 0): ?>
<div class="alert alert-success d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div><i class="bi bi-check-circle-fill me-2"></i><strong>Blood Bag Issued Successfully!</strong> Stock deducted and payment/due recorded.</div>
    <div class="d-flex gap-2">
        <a href="<?= e(url('pages/issue_bill.php?id=' . $justIssuedId)) ?>" class="btn btn-sm btn-dark"><i class="bi bi-receipt me-1"></i>Print Bill</a>
        <a href="<?= e(url('pages/issue_report.php?id=' . $justIssuedId)) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-file-earmark-medical me-1"></i>Print Cross Match Report</a>
    </div>
</div>
<?php endif; ?>

<form method="post" id="quickAddPartyForm" class="d-none">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="quick_add_party">
</form>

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
            <?= e($prePatName) ?> (<?= $prePatAge ?>Y / <?= e($prePatGender) ?>) &bull;
            Needs <?= blood_group_badge($prePatBg) ?> <strong><?= $reqRemBags ?> Bag<?= $reqRemBags === 1 ? '' : 's' ?></strong> (<?= e($linkedRequest['comp_short']) ?>) &bull;
            <?= e($linkedRequest['hospital_name']) ?>
        </div>
        <a href="<?= e(url('pages/quick_issue.php')) ?>" class="btn btn-sm btn-outline-dark py-0 px-2">Clear Link</a>
    </div>
    <?php endif; ?>

    <div class="row g-3">
        <!-- LEFT COLUMN: 1. Patient / Buyer Details + 2. Select Available Blood Bags (underneath Option 1) -->
        <div class="col-lg-7">
            <!-- OPTION 1 -->
            <div class="bbms-card p-3 mb-3">
                <label class="form-label fw-bold small">1. Patient Details (مریض کی تفصیل)</label>
                <div class="btn-group w-100 mb-3" role="group">
                    <input type="radio" class="btn-check" name="patient_mode" id="pmNew" value="new" <?= $initMode === 'new' ? 'checked' : '' ?>>
                    <label class="btn btn-sm btn-outline-danger" for="pmNew">New Patient</label>
                    <input type="radio" class="btn-check" name="patient_mode" id="pmExisting" value="existing" <?= $initMode === 'existing' ? 'checked' : '' ?>>
                    <label class="btn btn-sm btn-outline-primary" for="pmExisting">Existing Patient / Party (کھاتہ)</label>
                </div>

                <div id="newPatFields" class="row g-2">
                    <div class="col-12">
                        <label class="form-label small fw-semibold" id="lblPatName">Patient Full Name *</label>
                        <input type="text" name="new_patient_name" class="form-control form-control-sm" value="<?= e($prePatName) ?>" placeholder="Name">
                    </div>
                    <div class="col-md-4" id="newPatAgeWrap">
                        <label class="form-label small fw-semibold">Age</label>
                        <input type="number" name="new_patient_age" class="form-control form-control-sm" value="<?= (int)$prePatAge ?>" min="0" max="120">
                    </div>
                    <div class="col-md-4" id="newPatGenderWrap">
                        <label class="form-label small fw-semibold">Gender</label>
                        <select name="new_patient_gender" class="form-select form-select-sm">
                            <?php foreach (['Male', 'Female', 'Other'] as $gd): ?>
                            <option value="<?= $gd ?>" <?= $prePatGender === $gd ? 'selected' : '' ?>><?= $gd ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4" id="newPatBgWrap">
                        <label class="form-label small fw-semibold">Blood Group</label>
                        <select name="new_patient_blood_group" id="newPatBg" class="form-select form-select-sm">
                            <option value="">Auto / Any</option>
                            <?php foreach ($bloodGroups as $bg): ?><option value="<?= e($bg) ?>" <?= $prePatBg === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Hospital Name right below Blood Group & above Link Khata -->
                <div class="mt-2" id="qiHospitalWrap">
                    <label class="form-label small fw-semibold mb-1">Hospital Name (ہسپتال کا نام)</label>
                    <select name="hospital_id" id="qiHospitalSelect" class="form-select form-select-sm mb-1">
                        <option value="0">Walk-In / Direct Counter</option>
                        <option value="__custom__">+ Type Custom Hospital Name (خود نام لکھیں)</option>
                        <?php foreach ($hospitals as $hp):
                            $hpDue = (float)($hp['due_balance'] ?? 0);
                        ?><option value="<?= (int)$hp['id'] ?>" <?= $preHospId === (int)$hp['id'] ? 'selected' : '' ?>><?= e($hp['hospital_name']) ?> [<?= e($hp['hospital_code']) ?>]<?= $hpDue > 0 ? ' (Due: PKR ' . number_format($hpDue, 0) . ')' : '' ?></option><?php endforeach; ?>
                    </select>
                    <input type="text" name="custom_hospital_name" id="qiCustomHospital" class="form-control form-control-sm" placeholder="Or type hospital name directly (ہسپتال کا نام)">
                </div>

                <div id="newPatKhataWrap" class="mt-2">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="link_existing_khata" id="chkLinkKhata" value="1" checked>
                        <label class="form-check-label small text-primary fw-semibold" for="chkLinkKhata">
                            Link to existing Khata if same Party/Phone already exists (پرانے کھاتے میں جوڑیں)
                        </label>
                    </div>
                </div>

                <div id="existingPatFields" class="d-none">
                    <div class="mb-2">
                        <button type="button" class="btn btn-sm btn-primary w-100 fw-semibold" id="btnToggleQuickParty">
                            <i class="bi bi-plus-circle me-1"></i>Add New Hospital / Party
                        </button>
                    </div>

                    <div id="quickAddPartyBox" class="border border-primary rounded p-2 mb-2 bg-primary-subtle <?= $openAddParty ? '' : 'd-none' ?>">
                        <div class="small fw-bold text-primary mb-2"><i class="bi bi-hospital me-1"></i>Quick Add Hospital / Regular Party (نیا ہسپتال / مستقل پارٹی — کھاتہ)</div>
                        <div class="row g-2 align-items-end">
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold mb-1">Hospital / Party Name *</label>
                                <input type="text" form="quickAddPartyForm" name="quick_party_name" id="quickPartyName" class="form-control form-control-sm" placeholder="e.g. City Hospital / Dr. Ali">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold mb-1">Phone Number</label>
                                <input type="text" form="quickAddPartyForm" name="quick_party_phone" class="form-control form-control-sm" placeholder="0300-1234567">
                            </div>
                            <div class="col-md-3 d-flex gap-1">
                                <button type="submit" form="quickAddPartyForm" class="btn btn-sm btn-primary w-100 fw-semibold">Save &amp; Select</button>
                            </div>
                        </div>
                    </div>

                    <input type="text" class="form-control form-control-sm mb-2" placeholder="Search by Name, Phone, or Code..." data-filter-select="qiExistingPat">

                    <select name="existing_patient_id" id="qiExistingPat" class="form-select form-select-sm">
                        <option value="">-- Select Hospital / Regular Party / Existing Patient --</option>
                        <optgroup label="Hospitals / Regular Parties (ہسپتال / پارٹیز)">
                        <?php foreach ($hospitals as $hp):
                            if ($hp['hospital_name'] === 'Walk-In / Direct Counter') continue;
                            $hpDue = (float)($hp['due_balance'] ?? 0);
                            $hpVal = 'H:' . (int)$hp['id'];
                            $hpPhone = ($hp['contact_phone'] && $hp['contact_phone'] !== '—' && $hp['contact_phone'] !== '0000-0000000') ? $hp['contact_phone'] : '';
                        ?>
                        <option value="<?= e($hpVal) ?>"
                                <?= $preselectParty === $hpVal ? 'selected' : '' ?>
                                data-type="hospital"
                                data-bg=""
                                data-hosp="<?= (int)$hp['id'] ?>"
                                data-due="<?= e(number_format($hpDue, 2, '.', '')) ?>"
                                data-code="<?= e($hp['hospital_code']) ?>"
                                data-khata="<?= e(url('pages/party_ledger.php?mode=hospital&key=' . (int)$hp['id'])) ?>">
                            <?= e($hp['hospital_name']) ?> (Hospital) [<?= e($hp['hospital_code']) ?>]<?= $hpPhone ? ' — ' . e($hpPhone) : '' ?><?= $hpDue > 0 ? ' [Due: PKR ' . number_format($hpDue, 0) . ']' : '' ?>
                        </option>
                        <?php endforeach; ?>
                        </optgroup>
                        <optgroup label="Existing Patients / Individual Buyers">
                        <?php foreach ($patients as $pt):
                            $ptDue = (float)($pt['due_balance'] ?? 0);
                            $ptKey = bbms_party_key_from_row((string)$pt['full_name'], $pt['contact_phone'] ?? '', (int)($pt['hospital_id'] ?? 0));
                            $ptVal = 'P:' . (int)$pt['id'];
                        ?>
                        <option value="<?= e($ptVal) ?>"
                                <?= $preselectParty === $ptVal ? 'selected' : '' ?>
                                data-type="patient"
                                data-bg="<?= e($pt['blood_group']) ?>"
                                data-hosp="<?= (int)($pt['hospital_id'] ?? 0) ?>"
                                data-due="<?= e(number_format($ptDue, 2, '.', '')) ?>"
                                data-code="<?= e($pt['patient_code']) ?>"
                                data-khata="<?= e(url('pages/party_ledger.php?mode=buyer&key=' . urlencode($ptKey))) ?>">
                            <?= e($pt['full_name']) ?> [<?= e($pt['patient_code']) ?>] (<?= e(format_blood_group($pt['blood_group'])) ?>)<?= $pt['contact_phone'] ? ' — ' . e($pt['contact_phone']) : '' ?><?= $pt['hospital_name'] ? ' • ' . e($pt['hospital_name']) : '' ?><?= $ptDue > 0 ? ' [Due: PKR ' . number_format($ptDue, 0) . ']' : '' ?>
                        </option>
                        <?php endforeach; ?>
                        </optgroup>
                    </select>
                    <div id="qiPartyKhataBanner" class="alert alert-info py-2 px-3 small mt-2 mb-0 d-none d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <i class="bi bi-journal-text me-1"></i>
                            <strong>Khata Code:</strong> <code id="qiKhataCode"></code> &bull;
                            <strong>Previous Due (سابقہ بقایا):</strong> <span id="qiKhataDue" class="fw-bold text-primary"></span>
                        </div>
                        <a href="#" id="qiKhataLink" target="_blank" class="btn btn-sm btn-primary py-0 px-2">View Khata / Collect</a>
                    </div>
                </div>

                <hr class="my-3">
                <div class="row g-2">
                    <div class="col-md-4" id="qiDoctorWrap">
                        <label class="form-label small fw-semibold">Doctor / Attendant</label>
                        <input type="text" name="doctor_name" class="form-control form-control-sm" value="<?= e($preDoctor) ?>">
                    </div>
                    <div class="col-md-4" id="newPatDiagWrap">
                        <label class="form-label small fw-semibold">Diagnosis / Sale Note</label>
                        <input type="text" name="new_diagnosis" class="form-control form-control-sm" value="<?= e($preDiag) ?>" placeholder="e.g. Surgery / Anemia / Direct Sale">
                    </div>
                    <div class="col-md-4" id="qiRemarksWrap">
                        <label class="form-label small fw-semibold">Remarks</label>
                        <input type="text" name="notes" class="form-control form-control-sm" value="<?= e($preRemarks) ?>" placeholder="Optional note">
                    </div>
                </div>
            </div>

            <!-- OPTION 2 (Moved directly underneath Option 1) -->
            <div class="bbms-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                    <label class="fw-bold small mb-0">2. Select Available Blood Bag(s) to Issue / Sell (<?= count($availableUnits) ?> Ready)</label>
                    <div class="d-flex gap-1">
                        <select id="filterBagBg" class="form-select form-select-sm" style="width:120px;">
                            <option value="">All Groups</option>
                            <?php foreach ($bloodGroups as $bg): ?><option value="<?= e($bg) ?>" <?= $prePatBg === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option><?php endforeach; ?>
                            <option value="FFP">FFP</option>
                        </select>
                        <input type="text" id="filterBagTxt" class="form-control form-control-sm" style="width:150px;" placeholder="Bag # / Comp...">
                    </div>
                </div>
                <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                    <table class="table table-sm table-hover align-middle mb-0 small" id="availBagsTable">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th style="width:32px;">Pick</th>
                                <th>Bag #</th>
                                <th>Group</th>
                                <th>Component</th>
                                <th>Screening</th>
                                <th>Expiry</th>
                                <th class="text-end">Rate</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($availableUnits as $au): $dispBag = bbms_display_bag_no($au['barcode']); $isPreUnit = ($preselectUnitId > 0 && (int)$au['id'] === $preselectUnitId); ?>
                            <tr class="bag-row<?= $isPreUnit ? ' table-primary' : '' ?>" data-bg="<?= e($au['_bg']) ?>" data-search="<?= e(strtolower(($dispBag !== '' ? $dispBag : 'no bag') . ' ' . $au['_bg'] . ' ' . format_blood_group($au['_bg']) . ' ' . $au['comp_code'] . ' ' . $au['_method'])) ?>">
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
                                <td><?= e($au['comp_code']) ?> <span class="text-muted">(<?= (int)$au['volume_ml'] ?>mL)</span></td>
                                <td><span class="badge bg-light text-dark border"><?= e($au['_method']) ?></span></td>
                                <td><?= e(format_date($au['expiry_date'])) ?></td>
                                <td class="text-end fw-semibold"><?= number_format($au['_price'], 0) ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($availableUnits)): ?>
                            <tr><td colspan="7" class="text-center text-muted py-4">No available blood bags in stock. Donate or buy stock first.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Selected Bag / Donor Details (Editable per checked bag for Cross Match Report) -->
                <div id="selectedBagsDetailWrap" class="border border-primary-subtle rounded p-2 mt-3 bg-light d-none">
                    <div class="small fw-bold text-primary mb-2">
                        <i class="bi bi-pencil-square me-1"></i>Donor &amp; Bag Details for Report (ڈونر اور بیگ کی تفصیل — ایڈٹ کریں)
                    </div>
                    <div id="selectedBagsDetailList" class="d-flex flex-column gap-2"></div>
                </div>

                <!-- Cross Match Option & Receiver Details inside/below Option 2 -->
                <div class="border-top mt-3 pt-3">
                    <label class="form-label fw-bold small mb-2">Cross Match Option (کراس میچ)</label>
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
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold mb-1">Received By (Name)</label>
                            <input type="text" name="received_by" class="form-control form-control-sm" placeholder="Receiver full name (blank = patient/party)">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold mb-1">Receiver Phone</label>
                            <input type="text" name="receiver_phone" class="form-control form-control-sm" value="<?= e($preRecvPhone) ?>" placeholder="0300-...">
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- RIGHT COLUMN: 3. Billing Summary (Moved to Option 2's place) + Recent Issues -->
        <div class="col-lg-5">
            <!-- OPTION 3 -->
            <div class="bbms-card p-3 mb-3">
                <div class="fw-bold small mb-2">3. Billing Summary (ریٹس کے مطابق بل)</div>
                <div class="d-flex justify-content-between small mb-1"><span>Selected Bags:</span><strong id="sumCount">0</strong></div>
                <div class="d-flex justify-content-between small mb-2"><span>Subtotal:</span><strong id="sumSubtotal">0.00</strong></div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small mb-0">Discount</label>
                        <input type="number" step="0.01" min="0" name="discount_amount" id="inDiscount" class="form-control form-control-sm" value="0">
                    </div>
                    <div class="col-6">
                        <label class="form-label small mb-0">Payment Method</label>
                        <select name="payment_method" id="inPayMethod" class="form-select form-select-sm">
                            <?php foreach ($paymentMethods as $pm):
                                $pmLabel = $pm['item_label'];
                                $pmText = (strcasecmp($pmLabel, 'Due') === 0) ? 'Due — Receivable (رقم لینی ہے)' : $pmLabel;
                            ?><option value="<?= e($pmLabel) ?>"><?= e($pmText) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="d-flex justify-content-between align-items-center border-top pt-2 mb-2">
                    <span class="fw-bold">Net / Bill Total (<?= e(setting('currency_symbol', 'PKR')) ?>):</span>
                    <input type="number" step="0.01" min="0" name="custom_total_amount" id="sumNet" class="form-control form-control-sm fw-bold text-end" style="width:130px;font-size:1.05rem;" value="0.00">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1">Paid Amount</label>
                        <input type="number" step="0.01" min="0" name="paid_amount" id="inPaid" class="form-control form-control-sm fw-bold" value="0">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1 text-danger">Due / Balance</label>
                        <input type="text" id="sumDue" class="form-control form-control-sm fw-bold text-danger bg-light" value="0.00" readonly>
                    </div>
                </div>
                <div class="d-grid gap-2">
                    <button type="submit" name="submit_action" value="issue_report" class="btn btn-blood btn-lg w-100 fw-semibold">
                        <i class="bi bi-file-earmark-medical me-1"></i>Issue &amp; Print Cross Match Report + Consent
                    </button>
                    <div class="row g-2">
                        <div class="col-6">
                            <button type="submit" name="submit_action" value="issue_bill" class="btn btn-dark btn-sm w-100 fw-semibold py-2">
                                <i class="bi bi-receipt me-1"></i>Issue &amp; Print Bill
                            </button>
                        </div>
                        <div class="col-6">
                            <button type="submit" name="submit_action" value="issue_only" class="btn btn-outline-secondary btn-sm w-100 fw-semibold py-2">
                                <i class="bi bi-check2-circle me-1"></i>Save / Issue Only
                            </button>
                        </div>
                    </div>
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
                            <?php foreach ($recentIssues as $ri): ?>
                            <tr>
                                <td><code><?= e($ri['issue_code']) ?></code><div class="text-muted" style="font-size:0.7rem;"><?= e(format_date($ri['issue_datetime'])) ?></div></td>
                                <td><?= e($ri['patient_name']) ?></td>
                                <td><span class="badge bg-primary-subtle text-primary"><?= (int)$ri['qty'] ?></span></td>
                                <td>
                                    <?= format_money($ri['total_amount'] ?? 0) ?>
                                    <?php if ((float)($ri['balance_amount'] ?? 0) > 0): ?>
                                    <div><span class="badge bg-primary-subtle text-primary border border-primary-subtle">Receivable Due: <?= number_format((float)$ri['balance_amount'], 0) ?></span></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="d-flex gap-1">
                                        <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$ri['id'])) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" title="Print Bill"><i class="bi bi-receipt"></i></a>
                                        <a href="<?= e(url('pages/issue_report.php?id=' . (int)$ri['id'])) ?>" class="btn btn-sm btn-outline-danger py-0 px-2" title="Print Cross Match Report"><i class="bi bi-printer"></i></a>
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

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const pmNew = document.getElementById("pmNew");
    const pmEx = document.getElementById("pmExisting");
    const newBox = document.getElementById("newPatFields");
    const exBox = document.getElementById("existingPatFields");
    const newDiagWrap = document.getElementById("newPatDiagWrap");
    const newKhataWrap = document.getElementById("newPatKhataWrap");
    function syncPatMode() {
        const isEx = pmEx.checked;
        exBox.classList.toggle("d-none", !isEx);
        newBox.classList.toggle("d-none", isEx);
        if (newKhataWrap) newKhataWrap.classList.toggle("d-none", isEx);
        if (newDiagWrap) newDiagWrap.classList.toggle("d-none", isEx);
    }
    [pmNew, pmEx].forEach(el => { if (el) el.addEventListener("change", syncPatMode); });
    syncPatMode();

    const btnToggleQuickParty = document.getElementById("btnToggleQuickParty");
    const quickAddPartyBox = document.getElementById("quickAddPartyBox");
    const quickPartyName = document.getElementById("quickPartyName");
    if (btnToggleQuickParty && quickAddPartyBox) {
        btnToggleQuickParty.addEventListener("click", function(){
            const willOpen = quickAddPartyBox.classList.contains("d-none");
            quickAddPartyBox.classList.toggle("d-none");
            if (willOpen && quickPartyName) quickPartyName.focus();
        });
    }

    // Hospital custom name UX helper
    const hospSel = document.getElementById("qiHospitalSelect");
    const hospCustom = document.getElementById("qiCustomHospital");
    hospSel.addEventListener("change", function(){
        if (this.value === "__custom__") {
            hospCustom.focus();
            hospCustom.classList.add("border-primary");
        } else {
            hospCustom.classList.remove("border-primary");
            if (this.value !== "0") hospCustom.value = "";
        }
    });
    hospCustom.addEventListener("input", function(){
        if (this.value.trim() !== "") {
            hospSel.value = "__custom__";
            hospSel.dispatchEvent(new Event("bbms:sync"));
        }
    });

    const bgFilter = document.getElementById("filterBagBg");
    const txtFilter = document.getElementById("filterBagTxt");
    function filterBags() {
        const bg = bgFilter.value;
        const q = txtFilter.value.trim().toLowerCase();
        document.querySelectorAll("#availBagsTable tr.bag-row").forEach(function(tr){
            const okBg = !bg || tr.getAttribute("data-bg") === bg;
            const okTxt = !q || tr.getAttribute("data-search").indexOf(q) !== -1;
            tr.style.display = (okBg && okTxt) ? "" : "none";
        });
    }
    bgFilter.addEventListener("change", filterBags);
    txtFilter.addEventListener("input", filterBags);
    if (bgFilter.value) {
        const hasMatch = Array.from(document.querySelectorAll("#availBagsTable tr.bag-row")).some(tr => tr.getAttribute("data-bg") === bgFilter.value);
        if (hasMatch) {
            filterBags();
        } else {
            bgFilter.value = "";
        }
    }

    document.getElementById("newPatBg").addEventListener("change", function(){
        if (this.value) { bgFilter.value = this.value; filterBags(); }
    });
    const existingPatSel = document.getElementById("qiExistingPat");
    existingPatSel.addEventListener("change", function(){
        const opt = this.options[this.selectedIndex];
        const pType = opt ? (opt.getAttribute("data-type") || "") : "";
        const bg = opt ? (opt.getAttribute("data-bg") || "") : "";
        if (pType === "hospital") {
            bgFilter.value = "";
            filterBags();
        } else if (bg) {
            bgFilter.value = bg;
            filterBags();
        }
        const hospId = opt ? (opt.getAttribute("data-hosp") || "") : "";
        if (hospId && parseInt(hospId, 10) > 0 && hospSel) {
            hospSel.value = hospId;
            hospCustom.value = "";
            hospCustom.classList.remove("border-primary");
        }
        const banner = document.getElementById("qiPartyKhataBanner");
        if (banner && opt && opt.value) {
            document.getElementById("qiKhataCode").textContent = opt.getAttribute("data-code") || "";
            const dueVal = parseFloat(opt.getAttribute("data-due") || "0");
            document.getElementById("qiKhataDue").textContent = "PKR " + dueVal.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
            document.getElementById("qiKhataLink").href = opt.getAttribute("data-khata") || "#";
            banner.classList.remove("d-none");
        } else if (banner) {
            banner.classList.add("d-none");
        }
    });
    if (existingPatSel.value) {
        existingPatSel.dispatchEvent(new Event("change"));
    }

    const discEl = document.getElementById("inDiscount");
    const netEl = document.getElementById("sumNet");
    const paidEl = document.getElementById("inPaid");
    const dueEl = document.getElementById("sumDue");
    const payMethodEl = document.getElementById("inPayMethod");
    let paidEdited = false;
    let netEdited = false;
    paidEl.addEventListener("input", function(){ paidEdited = true; updateDue(); });
    netEl.addEventListener("input", function(){
        netEdited = true;
        const net = Math.max(0, parseFloat(netEl.value || "0"));
        const isDue = payMethodEl.value.toLowerCase().indexOf("due") !== -1;
        if (isDue) {
            paidEl.value = "0.00";
        } else if (!paidEdited) {
            paidEl.value = net.toFixed(2);
        }
        updateDue();
    });

    function updateDue() {
        const net = Math.max(0, parseFloat(netEl.value || "0"));
        const paid = Math.max(0, Math.min(net, parseFloat(paidEl.value || "0")));
        dueEl.value = Math.max(0, net - paid).toFixed(2);
    }

    function recalcTotals() {
        let count = 0, sub = 0;
        document.querySelectorAll(".bag-chk:checked").forEach(function(cb){
            count++;
            sub += parseFloat(cb.getAttribute("data-price") || "0");
        });
        const disc = Math.max(0, parseFloat(discEl.value || "0"));
        const calcNet = Math.max(0, sub - disc);
        document.getElementById("sumCount").textContent = count;
        document.getElementById("sumSubtotal").textContent = sub.toFixed(2);
        if (!netEdited) {
            netEl.value = calcNet.toFixed(2);
        }
        const net = Math.max(0, parseFloat(netEl.value || "0"));
        const isDue = payMethodEl.value.toLowerCase().indexOf("due") !== -1;
        if (isDue) {
            paidEl.value = "0.00";
            paidEl.readOnly = true;
        } else {
            paidEl.readOnly = false;
            if (!paidEdited) {
                paidEl.value = net.toFixed(2);
            }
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
            card.className = "border rounded bg-white p-2";
            card.setAttribute("data-unit-card", uid);

            const hdr = document.createElement("div");
            hdr.className = "small fw-semibold text-dark mb-1";
            hdr.textContent = "Bag #" + (idx + 1) + " (" + comp + ")";
            card.appendChild(hdr);

            const row = document.createElement("div");
            row.className = "row g-2";

            function mkInput(colCls, lbl, name, cls, val, ph, inputType) {
                const col = document.createElement("div");
                col.className = colCls;
                const l = document.createElement("label");
                l.className = "form-label small mb-0 text-muted";
                l.style.fontSize = "0.72rem";
                l.textContent = lbl;
                const inp = document.createElement("input");
                inp.type = inputType || "text";
                if (inputType === "number") { inp.min = "0"; inp.max = "1000"; }
                inp.name = name;
                inp.className = "form-control form-control-sm " + cls;
                inp.value = val;
                inp.placeholder = ph;
                col.appendChild(l);
                col.appendChild(inp);
                return col;
            }
            function mkSelect(colCls, lbl, name, cls, choices, curVal, noSearch) {
                const col = document.createElement("div");
                col.className = colCls;
                const l = document.createElement("label");
                l.className = "form-label small mb-0 text-muted";
                l.style.fontSize = "0.72rem";
                l.textContent = lbl;
                const sel = document.createElement("select");
                sel.name = name;
                sel.className = "form-select form-select-sm " + cls;
                if (noSearch) sel.setAttribute("data-no-search", "1");
                choices.forEach(function(optData){
                    const opt = document.createElement("option");
                    opt.value = optData.val;
                    opt.textContent = optData.label;
                    if (optData.val === curVal) opt.selected = true;
                    sel.appendChild(opt);
                });
                col.appendChild(l);
                col.appendChild(sel);
                return col;
            }

            row.appendChild(mkInput("col-12 col-md-5", "Donor Name", "donor_name_override[" + uid + "]", "ov-donor-name", dName, "Enter donor name", "text"));
            row.appendChild(mkInput("col-6 col-md-3", "Age (Years)", "donor_age_override[" + uid + "]", "ov-donor-age", dAge, "e.g. 28", "number"));
            row.appendChild(mkSelect("col-6 col-md-4", "Sex", "donor_sex_override[" + uid + "]", "ov-donor-sex", sexChoices, dSex, true));

            row.appendChild(mkSelect("col-6 col-md-3", "Blood Group", "donor_bg_override[" + uid + "]", "ov-donor-bg", bgChoices, dBg, false));
            row.appendChild(mkSelect("col-6 col-md-3", "Type / Component", "component_override[" + uid + "]", "ov-comp-code", compChoices, dComp, true));
            row.appendChild(mkInput("col-6 col-md-3", "Issue Qty (mL)", "volume_ml_override[" + uid + "]", "ov-vol-ml", dVol, "Blank = 1 Pint", "number"));
            row.appendChild(mkInput("col-6 col-md-3", "Blood Bag #", "bag_no_override[" + uid + "]", "ov-bag-no", dBag, "Enter bag #", "text"));

            card.appendChild(row);
            detailList.appendChild(card);
        });
    }

    payMethodEl.addEventListener("change", function(){
        paidEdited = false;
        recalcTotals();
    });
    document.getElementById("availBagsTable").addEventListener("change", function(e){
        if (e.target.classList.contains("bag-chk")) { netEdited = false; recalcTotals(); syncSelectedBagsDetails(); }
    });
    discEl.addEventListener("input", function(){ netEdited = false; recalcTotals(); });

    // Allow clicking row to toggle checkbox
    document.getElementById("availBagsTable").addEventListener("click", function(e){
        const tr = e.target.closest("tr.bag-row");
        if (!tr || e.target.tagName === "INPUT") return;
        const cb = tr.querySelector(".bag-chk");
        if (cb) { cb.checked = !cb.checked; netEdited = false; recalcTotals(); syncSelectedBagsDetails(); }
    });
    if (document.querySelector(".bag-chk:checked")) {
        recalcTotals();
        const firstCheckedRow = document.querySelector(".bag-chk:checked").closest("tr");
        if (firstCheckedRow) firstCheckedRow.scrollIntoView({ block: "nearest" });
    }
    syncSelectedBagsDetails();
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
