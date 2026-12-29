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

    $postUnitIds = array_values(array_unique(array_filter(array_map('intval', $_POST['unit_ids'] ?? []))));
    if (empty($postUnitIds)) {
        set_flash('danger', 'Please select at least one available blood bag to issue.');
        redirect('pages/issue_wizard.php');
    }

    $subToken = $_POST['sub_token'] ?? '';
    if (!consume_submission_token('issue_wizard', $subToken)) {
        set_flash('warning', 'Duplicate issue submission blocked.');
        redirect('pages/issue_wizard.php');
    }

    try {
        $res = bbms_execute_quick_issue($_POST, $uid, $bloodGroups);
        $dueText = $res['balance'] > 0 ? ' | Due Balance: ' . format_money($res['balance']) : '';
        set_flash('success', "Issued {$res['qty']} blood bag(s) ({$res['issue_code']}, {$res['xm_label']})! Stock updated (-{$res['qty']}){$dueText}.");
        $submitAction = $_POST['submit_action'] ?? 'issue_report';
        if ($submitAction === 'issue_bill') {
            redirect('pages/issue_bill.php?id=' . $res['issue_id']);
        }
        $viewQs = ($res['qty'] > 1) ? '&view=per_bag' : '';
        redirect('pages/issue_report.php?id=' . $res['issue_id'] . $viewQs);
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
        redirect('pages/issue_wizard.php');
    }
}

$formData = bbms_load_issue_form_data();
$availableUnits = $formData['availableUnits'];
$patients = $formData['patients'];
$hospitals = $formData['hospitals'];

$subToken = issue_submission_token('issue_wizard');

$unitsPayload = [];
foreach ($availableUnits as $au) {
    $compCode = strtoupper(trim((string)($au['comp_code'] ?? 'WB')));
    $isWb = in_array($compCode, ['WB', 'F.W.B', 'FWB'], true);
    $unitsPayload[] = [
        'id' => (int)$au['id'],
        'bag_no' => (string)$au['_bag_no'],
        'barcode' => (string)$au['barcode'],
        'bg' => (string)$au['_bg'],
        'comp' => $compCode,
        'comp_name' => (string)$au['comp_name'],
        'is_wb' => $isWb,
        'price' => (float)$au['_price'],
        'donor_name' => (string)$au['_donor_name'],
        'donor_age' => (string)($au['_donor_age'] ?? ''),
        'donor_sex' => (string)($au['_donor_sex'] ?? 'Male'),
        'source' => (string)$au['_source'],
        'exp' => format_date((string)$au['expiry_date']),
        'coll' => format_date((string)$au['collection_datetime']),
    ];
}

$patientsPayload = [];
foreach ($patients as $pt) {
    $patientsPayload[] = [
        'id' => (int)$pt['id'],
        'code' => (string)$pt['patient_code'],
        'name' => (string)$pt['full_name'],
        'bg' => (string)$pt['blood_group'],
        'phone' => (string)($pt['contact_phone'] ?? ''),
        'age' => (int)($pt['age_years'] ?? 0),
        'gender' => (string)($pt['gender'] ?? 'Male'),
        'hospital_id' => (int)($pt['hospital_id'] ?? 0),
        'hospital_name' => (string)($pt['hospital_name'] ?? ''),
        'due' => (float)($pt['due_balance'] ?? 0),
    ];
}

$hospitalsPayload = [];
foreach ($hospitals as $hp) {
    $hospitalsPayload[] = [
        'id' => (int)$hp['id'],
        'code' => (string)$hp['hospital_code'],
        'name' => (string)$hp['hospital_name'],
        'phone' => (string)($hp['contact_phone'] ?? ''),
        'due' => (float)($hp['due_balance'] ?? 0),
    ];
}

$page_title = 'Guided Issue (نیا آسان فلو)';
$page_subtitle = 'Step-by-step: Open PT / Party Sale → New PT / Regular PT / Bulk Sale → WB / Components → Entry & Report';
$breadcrumbs = [['label' => 'Guided Issue']];
$page_actions = '<a href="' . e(url('pages/quick_issue.php')) . '" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Old Patient Issue Page</a>';
include __DIR__ . '/../includes/layout_start.php';
?>

<style>
.iw-choice-card {
    border: 2px solid #dee2e6;
    border-radius: 14px;
    padding: 20px 16px;
    cursor: pointer;
    transition: all .15s ease;
    background: #fff;
    height: 100%;
    text-align: center;
}
.iw-choice-card:hover {
    border-color: #b91c1c;
    box-shadow: 0 6px 18px rgba(185, 28, 28, 0.12);
    transform: translateY(-2px);
}
.iw-choice-card.active {
    border-color: #b91c1c;
    background: #fef2f2;
}
.iw-step-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 12px;
    border-radius: 20px;
    font-size: 0.82rem;
    font-weight: 600;
    background: #f1f5f9;
    color: #475569;
    cursor: pointer;
}
.iw-step-pill.active {
    background: #b91c1c;
    color: #fff;
}
.iw-step-pill.done {
    background: #dcfce7;
    color: #166534;
}
.iw-bag-row {
    border: 1.5px solid #e2e8f0;
    border-radius: 10px;
    padding: 8px 12px;
    cursor: pointer;
    transition: all .12s ease;
}
.iw-bag-row:hover {
    border-color: #94a3b8;
    background: #f8fafc;
}
.iw-bag-row.selected {
    border-color: #b91c1c;
    background: #fef2f2;
}
.iw-prominent-select .form-select,
.iw-prominent-select .form-control,
.iw-prominent-select .ss-btn,
.iw-prominent-select .bbms-ss-btn {
    border: 2px solid #1e293b !important;
    font-size: 1.05rem !important;
    font-weight: 600 !important;
    min-height: 48px !important;
    background-color: #fff !important;
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.08) !important;
}
</style>

<!-- Guided Breadcrumb Bar -->
<div class="bbms-card p-2 px-3 mb-3 d-flex align-items-center justify-content-between flex-wrap gap-2">
    <div class="d-flex align-items-center flex-wrap gap-2" id="iwTrail">
        <span class="iw-step-pill active" data-goto="1">1. Issue Type</span>
        <i class="bi bi-chevron-right text-muted small"></i>
        <span class="iw-step-pill" data-goto="2" id="iwTrail2">2. Patient / Party</span>
        <i class="bi bi-chevron-right text-muted small"></i>
        <span class="iw-step-pill" data-goto="3" id="iwTrail3">3. Mode &amp; Product</span>
        <i class="bi bi-chevron-right text-muted small"></i>
        <span class="iw-step-pill" data-goto="4" id="iwTrail4">4. Select Bag &amp; Entry</span>
    </div>
    <button type="button" class="btn btn-sm btn-outline-secondary" id="iwBtnReset"><i class="bi bi-arrow-counterclockwise me-1"></i>Start Over</button>
</div>

<!-- STEP 1: Open PT vs Party Sale -->
<div id="iwStep1" class="bbms-card p-4 mb-3">
    <h2 class="h5 fw-bold text-center mb-1">Step 1: Kis ko Blood Issue Karna Hai?</h2>
    <p class="text-muted small text-center mb-4">Pehle muntakhib karein ke yeh Open Patient ki entry hai ya kisi Hospital / Regular Party Sale ki.</p>
    <div class="row g-3 justify-content-center">
        <div class="col-md-5">
            <div class="iw-choice-card" id="iwPickOpenPt">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger-subtle text-danger mb-2" style="width:56px;height:56px;">
                    <i class="bi bi-person-heart fs-2"></i>
                </div>
                <div class="fs-5 fw-bold text-dark">Open PT (مریض)</div>
                <div class="small text-muted mt-1">New Patient (Walk-in) ya Regular Patient (Patient Khata) ko blood issue aur Cross Match Report</div>
            </div>
        </div>
        <div class="col-md-5">
            <div class="iw-choice-card" id="iwPickPartySale">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-primary-subtle text-primary mb-2" style="width:56px;height:56px;">
                    <i class="bi bi-hospital fs-2"></i>
                </div>
                <div class="fs-5 fw-bold text-dark">Party Sale (پارٹی / ہسپتال)</div>
                <div class="small text-muted mt-1">Pehle Party select karein — phir us Party ke <strong>New PT</strong> ko Report ke saath issue ya direct <strong>Bulk Sale</strong></div>
            </div>
        </div>
    </div>
</div>

<!-- STEP 2A: Open PT -> New PT vs Regular PT -->
<div id="iwStep2Open" class="bbms-card p-4 mb-3 d-none">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 fw-bold mb-0">Step 2: Open PT — New PT ya Regular PT?</h2>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="iwGoStep(1)"><i class="bi bi-arrow-left me-1"></i>Back</button>
    </div>
    <div class="row g-3">
        <div class="col-md-6">
            <div class="iw-choice-card" id="iwOpenNewPt">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger-subtle text-danger mb-2" style="width:48px;height:48px;">
                    <i class="bi bi-person-plus-fill fs-4"></i>
                </div>
                <div class="fs-5 fw-bold text-dark">New PT (نیا مریض)</div>
                <div class="small text-muted mt-1">Naye patient ka naam likhein, bag select karein aur Cross Match Report banayein</div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="iw-choice-card" id="iwOpenRegPt">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-warning-subtle text-warning mb-2" style="width:48px;height:48px;">
                    <i class="bi bi-journal-text fs-4"></i>
                </div>
                <div class="fs-5 fw-bold text-dark">Regular PT (مریض کھاتہ)</div>
                <div class="small text-muted mt-1">Sirf registered regular patients (Thalassemia / Dialysis / Khata Patients) mein se select karein</div>
            </div>
        </div>
    </div>

    <div id="iwRegPtPickerBox" class="mt-4 pt-3 border-top d-none">
        <label class="form-label fw-bold text-dark">Select Regular Patient (مریض کھاتہ سے منتخب کریں) *</label>
        <div class="row g-2 align-items-center">
            <div class="col-md-8 iw-prominent-select">
                <select id="iwRegPtSelect" class="form-select form-select-lg border-2 border-dark fw-semibold" data-searchable="1">
                    <option value="">-- Search &amp; Select Regular Patient --</option>
                    <?php foreach ($patients as $pt): ?>
                    <option value="<?= (int)$pt['id'] ?>">
                        <?= e($pt['full_name']) ?> (<?= e(format_blood_group($pt['blood_group'])) ?>)<?= !empty($pt['contact_phone']) ? ' — ' . e($pt['contact_phone']) : '' ?><?= (float)$pt['due_balance'] > 0 ? ' [Due: ' . format_money($pt['due_balance']) . ']' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <button type="button" class="btn btn-blood w-100 fw-semibold" id="iwConfirmRegPt">Continue with Selected Patient &rarr;</button>
            </div>
        </div>
    </div>
</div>

<!-- STEP 2B: Party Sale -> Select Party -> New PT vs Bulk Sale -->
<div id="iwStep2Party" class="bbms-card p-4 mb-3 d-none">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 fw-bold mb-0">Step 2: Party Sale — Select Party (پارٹی منتخب کریں)</h2>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="iwGoStep(1)"><i class="bi bi-arrow-left me-1"></i>Back</button>
    </div>
    <div class="mb-4 iw-prominent-select">
        <label class="form-label fw-bold text-dark">Select Hospital / Regular Party *</label>
        <select id="iwPartySelect" class="form-select form-select-lg border-2 border-dark fw-semibold" data-searchable="1">
            <option value="">-- Search &amp; Select Party / Hospital --</option>
            <?php foreach ($hospitals as $hp): ?>
            <option value="<?= (int)$hp['id'] ?>">
                <?= e($hp['hospital_name']) ?> [<?= e($hp['hospital_code']) ?>]<?= (float)$hp['due_balance'] > 0 ? ' — Due: ' . format_money($hp['due_balance']) : '' ?>
            </option>
            <?php endforeach; ?>
        </select>
        <div id="iwPartyDueInfo" class="small text-muted mt-1"></div>
    </div>
    <div class="row g-3">
        <div class="col-md-6">
            <div class="iw-choice-card" id="iwPartyNewPt">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger-subtle text-danger mb-2" style="width:48px;height:48px;">
                    <i class="bi bi-file-earmark-medical fs-4"></i>
                </div>
                <div class="fs-5 fw-bold text-dark">New PT (Party ke Patient ko Issue + Report)</div>
                <div class="small text-muted mt-1">Patient ka naam (maslan Anisa) likhein — Report Patient ke naam par aur Bill/Khata selected Party mein jayega</div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="iw-choice-card" id="iwPartyBulkSale">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-dark-subtle text-dark mb-2" style="width:48px;height:48px;">
                    <i class="bi bi-truck fs-4"></i>
                </div>
                <div class="fs-5 fw-bold text-dark">Bulk Sale (بغیر رپورٹ بلک سیل)</div>
                <div class="small text-muted mt-1">Selected Party ko seedha multiple bags Bulk Stock Out karein (Bulk Sale page par le jayega)</div>
            </div>
        </div>
    </div>
</div>

<!-- STEP 3: Issue From Stock vs Direct Bleed -> WB vs Components -->
<div id="iwStep3Mode" class="bbms-card p-4 mb-3 d-none">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h2 class="h5 fw-bold mb-0">Step 3: Issue Mode &amp; Product Type</h2>
            <div class="small text-muted" id="iwStep3Context"></div>
        </div>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="iwStep3Back"><i class="bi bi-arrow-left me-1"></i>Back</button>
    </div>
    <div class="row g-3">
        <div class="col-md-6">
            <div class="border rounded-3 p-3 h-100 bg-light-subtle">
                <div class="fw-bold fs-5 text-primary mb-2"><i class="bi bi-box-seam me-2"></i>Issue From Stock (اسٹاک سے)</div>
                <p class="small text-muted mb-3">Ready stock mein maujood bags mein se select karke issue karein:</p>
                <div class="d-grid gap-2">
                    <button type="button" class="btn btn-blood fw-semibold py-2" id="iwStockWb"><i class="bi bi-droplet-fill me-1"></i>Whole Blood (WB) — Select Bag &rarr;</button>
                    <button type="button" class="btn btn-outline-primary fw-semibold py-2" id="iwStockComp"><i class="bi bi-layers-fill me-1"></i>Components (PCV / FFP / PLT) — Select Bag &rarr;</button>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="border rounded-3 p-3 h-100 bg-light-subtle">
                <div class="fw-bold fs-5 text-success mb-2"><i class="bi bi-droplet-half me-2"></i>Direct Bleed (فوری ڈونیشن)</div>
                <p class="small text-muted mb-3">Naya donor bleed karke seedha patient ko issue karein:</p>
                <div class="d-grid gap-2">
                    <button type="button" class="btn btn-success fw-semibold py-2" id="iwBleedWb"><i class="bi bi-heart-pulse me-1"></i>Direct Bleed — Whole Blood (WB) &rarr;</button>
                    <button type="button" class="btn btn-outline-success fw-semibold py-2" id="iwBleedComp"><i class="bi bi-layers-half me-1"></i>Direct Bleed — Components &rarr;</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- STEP 4: Bag Selection, Patient Info & Billing Form -->
<form method="post" id="iwStep4Form" class="d-none">
    <?= csrf_field() ?>
    <input type="hidden" name="sub_token" value="<?= e($subToken) ?>">
    <input type="hidden" name="patient_mode" id="iwPostPatientMode" value="new">
    <input type="hidden" name="existing_patient_id" id="iwPostExistingPt" value="">
    <input type="hidden" name="bill_party_hospital_id" id="iwPostBillParty" value="0">
    <input type="hidden" name="link_existing_khata" value="1">
    <input type="hidden" name="submit_action" id="iwPostSubmitAction" value="issue_report">

    <div class="row g-3">
        <!-- Left: Bag Selection -->
        <div class="col-lg-6">
            <div class="bbms-card p-3 h-100">
                <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                    <div>
                        <span class="fw-bold text-dark"><i class="bi bi-droplet-fill text-danger me-1"></i>Select Bag(s)</span>
                        <span class="badge bg-primary ms-1" id="iwBagFilterLabel">WB</span>
                    </div>
                    <div class="d-flex gap-1">
                        <button type="button" class="btn btn-sm btn-outline-primary" id="iwBtnExpandAll"><i class="bi bi-arrows-expand me-1"></i>Expand All</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="iwGoStep(3)"><i class="bi bi-arrow-left me-1"></i>Change WB/Comp</button>
                    </div>
                </div>
                <div class="d-flex gap-2 mb-2 flex-wrap">
                    <input type="text" id="iwBagSearch" class="form-control form-control-sm flex-grow-1" placeholder="Search Bag #, Blood Group, Donor...">
                    <select id="iwBagBgFilter" class="form-select form-select-sm" style="width:120px;">
                        <option value="">All Groups</option>
                        <?php foreach ($bloodGroups as $bg): ?>
                        <option value="<?= e($bg) ?>"><?= e(format_blood_group($bg)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div id="iwBagList" class="d-flex flex-column gap-2" style="max-height:460px;overflow-y:auto;"></div>
            </div>
        </div>

        <!-- Right: Patient Details + Billing -->
        <div class="col-lg-6">
            <div class="bbms-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold text-dark"><i class="bi bi-person-vcard text-primary me-1"></i>Patient &amp; Khata Details</span>
                    <span class="badge bg-light text-dark border" id="iwContextBadge"></span>
                </div>

                <div id="iwBillPartyBanner" class="alert alert-info py-2 px-3 small fw-semibold mb-2 d-none"></div>

                <div id="iwRegPtSummary" class="border rounded p-2 bg-light-subtle mb-2 d-none"></div>

                <div id="iwNewPtFields">
                    <div class="small fw-bold text-danger border-bottom pb-1 mb-2"><i class="bi bi-person-fill me-1"></i>Patient Detail (مریض کی تفصیل)</div>
                    <div class="row g-2">
                        <div class="col-md-7">
                            <label class="form-label small fw-semibold mb-1">Patient Full Name *</label>
                            <input type="text" name="new_patient_name" id="iwPtName" class="form-control form-control-sm" placeholder="e.g. Anisa">
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label small fw-semibold mb-1">Age</label>
                            <input type="number" name="new_patient_age" id="iwPtAge" class="form-control form-control-sm" min="0" max="120">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small fw-semibold mb-1">Gender</label>
                            <select name="new_patient_gender" id="iwPtGender" class="form-select form-select-sm">
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                        <div class="col-6 col-md-4">
                            <label class="form-label small fw-semibold mb-1">Patient Blood Group</label>
                            <select name="new_patient_blood_group" id="iwPtBg" class="form-select form-select-sm">
                                <option value="">Same as Bag</option>
                                <?php foreach ($bloodGroups as $bg): ?>
                                <option value="<?= e($bg) ?>"><?= e(format_blood_group($bg)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-md-8" id="iwPtHospWrap">
                            <label class="form-label small fw-semibold mb-1">Hospital Name (ہسپتال کا نام)</label>
                            <select name="hospital_id" id="iwPtHospital" class="form-select form-select-sm" data-searchable="1">
                                <option value="0">Pvt / Walk-in</option>
                                <?php foreach ($hospitals as $hp): ?>
                                <option value="<?= (int)$hp['id'] ?>"><?= e($hp['hospital_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Donor Detail Card -->
            <div class="bbms-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold text-dark"><i class="bi bi-heart-pulse text-danger me-1"></i>Donor Detail (ڈونر کی تفصیل)</span>
                    <div style="width:190px;">
                        <select name="crossmatch_mode" class="form-select form-select-sm fw-semibold">
                            <option value="compatible">Cross Match Compatible</option>
                            <option value="without">Without Cross Match</option>
                        </select>
                    </div>
                </div>
                <div id="iwDonorRowsBox" class="small text-muted">Select bag(s) from the left to see / edit Donor &amp; Bag details.</div>
            </div>

            <div class="bbms-card p-3">
                <div class="fw-bold text-dark mb-2"><i class="bi bi-cash-coin text-success me-1"></i>Billing &amp; Payment (بلنگ)</div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1">Selected Bags</label>
                        <div class="fw-bold fs-5 text-primary" id="iwSelCount">0</div>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1">Net / Bill Total (PKR)</label>
                        <input type="number" step="0.01" min="0" name="custom_total_amount" id="iwBillTotal" class="form-control form-control-sm fw-bold text-end" value="0.00">
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold mb-1">Discount</label>
                        <input type="number" step="0.01" min="0" name="discount_amount" id="iwDiscount" class="form-control form-control-sm" value="0">
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold mb-1">Payment Method</label>
                        <select name="payment_method" id="iwPayMethod" class="form-select form-select-sm">
                            <?php foreach ($paymentMethods as $pm):
                                $pmLabel = is_array($pm) ? (string)($pm['item_label'] ?? '') : (string)$pm;
                                $pmText = (strcasecmp($pmLabel, 'Due') === 0) ? 'Due — Receivable' : $pmLabel;
                            ?>
                            <option value="<?= e($pmLabel) ?>"><?= e($pmText) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold mb-1">Paid Amount</label>
                        <input type="number" step="0.01" min="0" name="paid_amount" id="iwPaid" class="form-control form-control-sm fw-bold" value="0">
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold mb-1">Due / Balance</label>
                        <div class="form-control form-control-sm bg-light fw-bold text-danger text-end" id="iwDueDisplay">0.00</div>
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold mb-1">Ref By (Optional)</label>
                        <input type="text" name="ref_by" class="form-control form-control-sm" placeholder="Dr / Referral">
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold mb-1">Share (دینے ہیں)</label>
                        <input type="number" step="0.01" min="0" name="share_amount" class="form-control form-control-sm" value="0">
                    </div>
                </div>

                <div class="d-grid gap-2 mt-3">
                    <button type="submit" class="btn btn-blood fw-bold py-2" onclick="document.getElementById('iwPostSubmitAction').value='issue_report';">
                        <i class="bi bi-file-earmark-medical me-1"></i>Issue &amp; Open Cross Match Report
                    </button>
                    <button type="submit" class="btn btn-outline-dark btn-sm fw-semibold" onclick="document.getElementById('iwPostSubmitAction').value='issue_bill';">
                        <i class="bi bi-receipt me-1"></i>Issue &amp; Print Bill
                    </button>
                </div>
            </div>
        </div>
    </div>
</form>

<script>
(function () {
    const UNITS = <?= json_encode($unitsPayload, JSON_UNESCAPED_UNICODE) ?>;
    const PATIENTS = <?= json_encode($patientsPayload, JSON_UNESCAPED_UNICODE) ?>;
    const HOSPITALS = <?= json_encode($hospitalsPayload, JSON_UNESCAPED_UNICODE) ?>;
    const DIRECT_BLEED_URL = <?= json_encode(url('pages/direct_donor_issue.php')) ?>;
    const BULK_SALE_URL = <?= json_encode(url('pages/bulk_sale.php')) ?>;

    const state = {
        step: 1,
        flow: '',       // 'open' | 'party'
        subFlow: '',    // 'new_pt' | 'reg_pt'
        patientId: 0,
        partyId: 0,
        compMode: 'wb', // 'wb' | 'comp'
        selectedUnits: new Set(),
        paidEdited: false
    };

    const $ = (id) => document.getElementById(id);
    const hideAllSteps = () => {
        ['iwStep1', 'iwStep2Open', 'iwStep2Party', 'iwStep3Mode', 'iwStep4Form'].forEach((id) => {
            $(id).classList.add('d-none');
        });
    };

    window.iwGoStep = function (n) {
        state.step = n;
        hideAllSteps();
        document.querySelectorAll('.iw-step-pill').forEach((el) => {
            const g = parseInt(el.dataset.goto, 10);
            el.classList.remove('active', 'done');
            if (g === n) el.classList.add('active');
            else if (g < n) el.classList.add('done');
        });
        if (n === 1) $('iwStep1').classList.remove('d-none');
        if (n === 2) {
            if (state.flow === 'open') $('iwStep2Open').classList.remove('d-none');
            else $('iwStep2Party').classList.remove('d-none');
        }
        if (n === 3) {
            updateStep3Context();
            $('iwStep3Mode').classList.remove('d-none');
        }
        if (n === 4) {
            setupStep4();
            $('iwStep4Form').classList.remove('d-none');
        }
    };

    function updateStep3Context() {
        if (state.flow === 'open' && state.subFlow === 'new_pt') {
            $('iwStep3Context').textContent = 'Open PT → New PT';
        } else if (state.flow === 'open' && state.subFlow === 'reg_pt') {
            const pt = PATIENTS.find((p) => p.id === state.patientId);
            $('iwStep3Context').textContent = 'Open PT → Regular PT: ' + (pt ? pt.name : '');
        } else if (state.flow === 'party') {
            const hp = HOSPITALS.find((h) => h.id === state.partyId);
            $('iwStep3Context').textContent = 'Party Sale (' + (hp ? hp.name : '') + ') → New PT';
        }
    }

    $('iwPickOpenPt').addEventListener('click', () => {
        state.flow = 'open';
        state.partyId = 0;
        $('iwTrail2').textContent = '2. Open PT (New / Regular)';
        iwGoStep(2);
    });

    $('iwPickPartySale').addEventListener('click', () => {
        state.flow = 'party';
        state.patientId = 0;
        $('iwTrail2').textContent = '2. Party Sale (Select Party)';
        iwGoStep(2);
    });

    $('iwOpenNewPt').addEventListener('click', () => {
        state.subFlow = 'new_pt';
        state.patientId = 0;
        $('iwRegPtPickerBox').classList.add('d-none');
        iwGoStep(3);
    });

    $('iwOpenRegPt').addEventListener('click', () => {
        $('iwRegPtPickerBox').classList.remove('d-none');
    });

    $('iwConfirmRegPt').addEventListener('click', () => {
        const pid = parseInt($('iwRegPtSelect').value || '0', 10);
        if (!pid) {
            alert('Please select a Regular Patient first.');
            return;
        }
        state.subFlow = 'reg_pt';
        state.patientId = pid;
        iwGoStep(3);
    });

    $('iwPartySelect').addEventListener('change', () => {
        const hid = parseInt($('iwPartySelect').value || '0', 10);
        state.partyId = hid;
        const hp = HOSPITALS.find((h) => h.id === hid);
        $('iwPartyDueInfo').textContent = hp ? ('Selected: ' + hp.name + (hp.due > 0 ? ' | Current Due: PKR ' + hp.due.toFixed(2) : '')) : '';
    });

    $('iwPartyNewPt').addEventListener('click', () => {
        const hid = parseInt($('iwPartySelect').value || '0', 10);
        if (!hid) {
            alert('Pehle Party / Hospital select karein.');
            return;
        }
        state.partyId = hid;
        state.subFlow = 'new_pt';
        iwGoStep(3);
    });

    $('iwPartyBulkSale').addEventListener('click', () => {
        const hid = parseInt($('iwPartySelect').value || '0', 10);
        if (!hid) {
            alert('Pehle Party / Hospital select karein.');
            return;
        }
        window.location.href = BULK_SALE_URL + '?mode=existing&party=' + encodeURIComponent('H:' + hid);
    });

    $('iwStep3Back').addEventListener('click', () => iwGoStep(2));
    $('iwBtnReset').addEventListener('click', () => window.location.reload());

    $('iwStockWb').addEventListener('click', () => { state.compMode = 'wb'; iwGoStep(4); });
    $('iwStockComp').addEventListener('click', () => { state.compMode = 'comp'; iwGoStep(4); });

    function goDirectBleed() {
        const params = new URLSearchParams();
        if (state.flow === 'party' && state.partyId > 0) params.set('hospital_id', String(state.partyId));
        if (state.flow === 'open' && state.subFlow === 'reg_pt' && state.patientId > 0) {
            const pt = PATIENTS.find((p) => p.id === state.patientId);
            if (pt) {
                params.set('pt_name', pt.name);
                if (pt.age > 0) params.set('pt_age', String(pt.age));
                if (pt.gender) params.set('pt_gender', pt.gender);
                if (pt.bg) params.set('pt_bg', pt.bg);
                if (pt.hospital_id > 0) params.set('hospital_id', String(pt.hospital_id));
            }
        }
        window.location.href = DIRECT_BLEED_URL + (params.toString() ? ('?' + params.toString()) : '');
    }
    $('iwBleedWb').addEventListener('click', goDirectBleed);
    $('iwBleedComp').addEventListener('click', goDirectBleed);

    function setupStep4() {
        state.selectedUnits.clear();
        state.paidEdited = false;
        $('iwBagFilterLabel').textContent = state.compMode === 'wb' ? 'Whole Blood (WB)' : 'Components (PCV/FFP/PLT)';

        if (state.flow === 'open' && state.subFlow === 'reg_pt') {
            const pt = PATIENTS.find((p) => p.id === state.patientId);
            $('iwPostPatientMode').value = 'existing';
            $('iwPostExistingPt').value = 'P:' + state.patientId;
            $('iwPostBillParty').value = '0';
            $('iwNewPtFields').classList.add('d-none');
            $('iwPtName').required = false;
            $('iwRegPtSummary').classList.remove('d-none');
            $('iwRegPtSummary').innerHTML = pt
                ? '<div class="fw-bold text-dark">' + pt.name + ' <span class="badge bg-danger ms-1">' + pt.bg + '</span></div>'
                  + '<div class="small text-muted">' + (pt.phone || '') + (pt.due > 0 ? ' • Current Due: <strong class="text-danger">PKR ' + pt.due.toFixed(2) + '</strong>' : '') + '</div>'
                : '';
            $('iwBillPartyBanner').classList.add('d-none');
            $('iwContextBadge').textContent = 'Regular PT (Patient Khata)';
        } else if (state.flow === 'party') {
            const hp = HOSPITALS.find((h) => h.id === state.partyId);
            $('iwPostPatientMode').value = 'new';
            $('iwPostExistingPt').value = '';
            $('iwPostBillParty').value = String(state.partyId);
            $('iwNewPtFields').classList.remove('d-none');
            $('iwPtName').required = true;
            $('iwRegPtSummary').classList.add('d-none');
            $('iwBillPartyBanner').classList.remove('d-none');
            $('iwBillPartyBanner').innerHTML = '<i class="bi bi-journal-check me-1"></i>Bill &amp; Khata Party: <strong>' + (hp ? hp.name : '') + '</strong> (رپورٹ نیچے لکھے مریض کے نام پر بنے گی)';
            $('iwPtHospital').value = String(state.partyId);
            $('iwContextBadge').textContent = 'Party Sale → New PT';
        } else {
            $('iwPostPatientMode').value = 'new';
            $('iwPostExistingPt').value = '';
            $('iwPostBillParty').value = '0';
            $('iwNewPtFields').classList.remove('d-none');
            $('iwPtName').required = true;
            $('iwRegPtSummary').classList.add('d-none');
            $('iwBillPartyBanner').classList.add('d-none');
            $('iwContextBadge').textContent = 'Open PT → New PT';
        }

        renderBagList();
        recalcBilling();
    }

    const expandedGroups = new Set();
    let allExpanded = false;
    $('iwBtnExpandAll').addEventListener('click', () => {
        allExpanded = !allExpanded;
        $('iwBtnExpandAll').innerHTML = allExpanded
            ? '<i class="bi bi-arrows-collapse me-1"></i>Collapse All'
            : '<i class="bi bi-arrows-expand me-1"></i>Expand All';
        renderBagList();
    });

    function renderBagList() {
        const q = ($('iwBagSearch').value || '').trim().toLowerCase();
        const bgF = $('iwBagBgFilter').value || '';
        const list = $('iwBagList');
        list.innerHTML = '';

        const filtered = UNITS.filter((u) => {
            if (state.compMode === 'wb' && !u.is_wb) return false;
            if (state.compMode === 'comp' && u.is_wb) return false;
            if (bgF && u.bg !== bgF) return false;
            if (q && !(u.bag_no.toLowerCase().includes(q) || u.bg.toLowerCase().includes(q) || u.donor_name.toLowerCase().includes(q) || u.comp.toLowerCase().includes(q))) return false;
            return true;
        });

        const groupOrder = ['A +ve', 'B +ve', 'O +ve', 'AB +ve', 'A -ve', 'B -ve', 'O -ve', 'AB -ve'];
        const buckets = [];
        groupOrder.forEach((bg) => {
            const rows = filtered.filter((u) => u.bg === bg && (state.compMode === 'wb' || !['FFP', 'PLS'].includes(u.comp)));
            if (!bgF || bgF === bg) {
                buckets.push({ key: bg, label: bg, isNeg: bg.includes('-ve'), isFfp: false, rows });
            }
        });
        if (state.compMode === 'comp') {
            const ffpRows = filtered.filter((u) => ['FFP', 'PLS'].includes(u.comp));
            buckets.push({ key: 'FFP', label: 'FFP (Fresh Frozen Plasma)', isNeg: false, isFfp: true, rows: ffpRows });
        }

        const forceOpen = (q !== '' || bgF !== '' || allExpanded);
        buckets.forEach((bk) => {
            const isOpen = forceOpen || expandedGroups.has(bk.key);
            const hdrBg = bk.isFfp ? 'bg-info-subtle border-info' : (bk.isNeg ? 'bg-primary-subtle border-primary' : 'bg-danger-subtle border-danger');
            const badgeCls = bk.isFfp ? 'bg-info text-dark' : (bk.isNeg ? 'bg-primary' : 'bg-danger');

            const card = document.createElement('div');
            card.className = 'border rounded overflow-hidden';

            const hdr = document.createElement('div');
            hdr.className = hdrBg + ' px-2 py-2 d-flex justify-content-between align-items-center';
            hdr.style.cursor = 'pointer';
            hdr.innerHTML =
                '<div class="d-flex align-items-center gap-2">'
                + '<span class="badge ' + badgeCls + ' fs-6">' + bk.label + '</span>'
                + '<span class="small fw-bold text-dark">' + bk.rows.length + ' Bag' + (bk.rows.length === 1 ? '' : 's') + '</span>'
                + '</div>'
                + '<span class="btn btn-sm btn-light py-0 px-2 fw-semibold">' + (isOpen ? 'Close ▲' : 'Open ▼') + '</span>';
            hdr.addEventListener('click', () => {
                if (expandedGroups.has(bk.key)) expandedGroups.delete(bk.key);
                else expandedGroups.add(bk.key);
                renderBagList();
            });
            card.appendChild(hdr);

            if (isOpen) {
                const body = document.createElement('div');
                body.className = 'p-2 d-flex flex-column gap-1 bg-white';
                if (!bk.rows.length) {
                    body.innerHTML = '<div class="text-muted small text-center py-2">No bags available</div>';
                } else {
                    bk.rows.forEach((u) => {
                        const checked = state.selectedUnits.has(u.id);
                        const div = document.createElement('div');
                        div.className = 'iw-bag-row d-flex align-items-center justify-content-between gap-2' + (checked ? ' selected' : '');
                        div.innerHTML =
                            '<div class="d-flex align-items-center gap-2">'
                            + '<input type="checkbox" class="form-check-input mt-0" ' + (checked ? 'checked' : '') + '>'
                            + '<div>'
                            + '<div class="fw-bold small text-dark">Bag #' + u.bag_no + ' <span class="badge bg-danger ms-1">' + u.bg + '</span> <span class="badge bg-secondary-subtle text-dark">' + u.comp + '</span></div>'
                            + '<div class="text-muted" style="font-size:0.75rem;">' + (u.donor_name ? 'Donor: ' + u.donor_name + ' • ' : '') + 'Exp: ' + u.exp + '</div>'
                            + '</div></div>'
                            + '<div class="fw-bold small text-success text-nowrap">PKR ' + u.price.toFixed(0) + '</div>';
                        div.addEventListener('click', () => {
                            if (state.selectedUnits.has(u.id)) state.selectedUnits.delete(u.id);
                            else state.selectedUnits.add(u.id);
                            renderBagList();
                            recalcBilling();
                        });
                        body.appendChild(div);
                    });
                }
                card.appendChild(body);
            }
            list.appendChild(card);
        });
    }

    function recalcBilling() {
        const box = $('iwDonorRowsBox');
        box.innerHTML = '';
        let total = 0;
        let count = 0;
        if (state.selectedUnits.size === 0) {
            box.innerHTML = '<div class="small text-muted">Select bag(s) from the left to see / edit Donor &amp; Bag details.</div>';
        }
        state.selectedUnits.forEach((uid) => {
            const u = UNITS.find((x) => x.id === uid);
            if (!u) return;
            count++;
            total += u.price;
            const dName = (u.donor_name || u.source || 'Blood Bank Stock').replace(/"/g, '&quot;');
            const dAge = (u.donor_age || '').replace(/"/g, '&quot;');
            const dSex = u.donor_sex || 'Male';
            const dBg = u.bg.replace(/"/g, '&quot;');
            const dComp = u.comp.replace(/"/g, '&quot;');
            const dBag = u.bag_no.replace(/"/g, '&quot;');
            box.insertAdjacentHTML('beforeend',
                '<div class="border rounded p-2 mb-2 bg-light-subtle">'
                + '<input type="hidden" name="unit_ids[]" value="' + u.id + '">'
                + '<div class="row g-2">'
                + '<div class="col-6"><label class="form-label mb-0" style="font-size:0.72rem;">Donor Name *</label>'
                + '<input type="text" name="donor_name_override[' + u.id + ']" class="form-control form-control-sm" value="' + dName + '" required></div>'
                + '<div class="col-3"><label class="form-label mb-0" style="font-size:0.72rem;">Age</label>'
                + '<input type="number" name="donor_age_override[' + u.id + ']" class="form-control form-control-sm" value="' + dAge + '" min="16" max="80"></div>'
                + '<div class="col-3"><label class="form-label mb-0" style="font-size:0.72rem;">Sex</label>'
                + '<select name="donor_sex_override[' + u.id + ']" class="form-select form-select-sm">'
                + '<option value="Male"' + (dSex === 'Male' ? ' selected' : '') + '>Male</option>'
                + '<option value="Female"' + (dSex === 'Female' ? ' selected' : '') + '>Female</option>'
                + '<option value="Other"' + (dSex === 'Other' ? ' selected' : '') + '>Other</option>'
                + '</select></div>'
                + '<div class="col-4"><label class="form-label mb-0" style="font-size:0.72rem;">Blood Group *</label>'
                + '<input type="text" name="donor_bg_override[' + u.id + ']" class="form-control form-control-sm" value="' + dBg + '" required></div>'
                + '<div class="col-4"><label class="form-label mb-0" style="font-size:0.72rem;">Type *</label>'
                + '<input type="text" name="component_override[' + u.id + ']" class="form-control form-control-sm" value="' + dComp + '" required></div>'
                + '<div class="col-4"><label class="form-label mb-0" style="font-size:0.72rem;">Blood Bag # *</label>'
                + '<input type="text" name="bag_no_override[' + u.id + ']" class="form-control form-control-sm" value="' + dBag + '" required></div>'
                + '</div></div>'
            );
        });
        $('iwSelCount').textContent = String(count);
        $('iwBillTotal').value = total.toFixed(2);
        if (!state.paidEdited) {
            const disc = parseFloat($('iwDiscount').value || '0') || 0;
            $('iwPaid').value = Math.max(0, total - disc).toFixed(2);
        }
        updateDue();
    }

    function updateDue() {
        const total = parseFloat($('iwBillTotal').value || '0') || 0;
        const disc = parseFloat($('iwDiscount').value || '0') || 0;
        const paid = parseFloat($('iwPaid').value || '0') || 0;
        const due = Math.max(0, total - disc - paid);
        $('iwDueDisplay').textContent = due.toFixed(2);
    }

    $('iwBagSearch').addEventListener('input', renderBagList);
    $('iwBagBgFilter').addEventListener('change', renderBagList);
    $('iwBillTotal').addEventListener('input', () => {
        if (!state.paidEdited) {
            const total = parseFloat($('iwBillTotal').value || '0') || 0;
            const disc = parseFloat($('iwDiscount').value || '0') || 0;
            $('iwPaid').value = Math.max(0, total - disc).toFixed(2);
        }
        updateDue();
    });
    $('iwDiscount').addEventListener('input', updateDue);
    $('iwPaid').addEventListener('input', () => { state.paidEdited = true; updateDue(); });

    $('iwStep4Form').addEventListener('submit', (e) => {
        if (state.selectedUnits.size === 0) {
            e.preventDefault();
            alert('Kam az kam ek Blood Bag select karein.');
            return;
        }
        if ($('iwPostPatientMode').value === 'new' && $('iwPtName').value.trim() === '') {
            e.preventDefault();
            alert('Patient Full Name zaroori hai.');
            $('iwPtName').focus();
        }
    });
})();
</script>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
