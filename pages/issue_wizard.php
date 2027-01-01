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
            $hPhone = trim((string)($_POST['hospital_phone'] ?? ''));
            if ($hName === '') {
                throw new RuntimeException('Please enter Party / Hospital Name.');
            }
            $hosp = bbms_create_or_update_quick_hospital($hName, $hPhone, $uid);
            echo json_encode([
                'ok' => true,
                'id' => (int)$hosp['id'],
                'hospital_name' => (string)$hosp['hospital_name'],
                'hospital_code' => (string)$hosp['hospital_code'],
                'phone' => (string)($hosp['contact_phone'] ?? $hPhone),
                'due' => 0.0,
            ]);
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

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
$consumables = bbms_get_consumables();

$subToken = issue_submission_token('issue_wizard');

$unitsPayload = [];
$wbAvailCount = 0;
$compAvailCount = 0;
foreach ($availableUnits as $au) {
    $compCode = strtoupper(trim((string)($au['comp_code'] ?? 'WB')));
    $bgVal = strtoupper(trim((string)($au['_bg'] ?? '')));
    $isPureWb = in_array($compCode, ['WB', 'F.W.B', 'FWB'], true);
    $isPlasma = in_array($compCode, ['FFP', 'PLS'], true) || $bgVal === 'FFP';
    $isBloodBag = !$isPlasma; // Matches Dashboard (WB + RBC/PRBC + PLT)
    if ($isBloodBag) {
        $wbAvailCount++;
    }
    if (!$isPureWb) {
        $compAvailCount++;
    }
    $srcInfo = is_array($au['_source'] ?? null) ? $au['_source'] : [];
    $srcName = trim((string)($srcInfo['name'] ?? ''));
    $srcPath = trim((string)($srcInfo['path'] ?? ''));
    $srcLabel = $srcName . ($srcPath !== '' && strcasecmp($srcName, $srcPath) !== 0 ? ' (' . $srcPath . ')' : '');
    $unitsPayload[] = [
        'id' => (int)$au['id'],
        'bag_no' => (string)$au['_bag_no'],
        'barcode' => (string)$au['barcode'],
        'bg' => (string)$au['_bg'],
        'comp' => $compCode,
        'comp_name' => (string)$au['comp_name'],
        'is_wb' => $isPureWb,
        'is_blood' => $isBloodBag,
        'is_comp' => !$isPureWb,
        'price' => (float)$au['_price'],
        'donor_name' => (string)$au['_donor_name'],
        'donor_age' => (string)($au['_donor_age'] ?? ''),
        'donor_sex' => (string)($au['_donor_sex'] ?? 'Male'),
        'source' => $srcLabel,
        'source_name' => $srcName,
        'screening' => (string)($au['_method'] ?? 'Simple'),
        'vol_ml' => (int)($au['volume_ml'] ?? 0),
        'exp' => format_date((string)$au['expiry_date']),
        'coll' => format_date((string)$au['collection_datetime']),
    ];
}

$hospNameIdMap = [];
foreach ($hospitals as $hp) {
    $hpNmLow = strtolower(trim((string)($hp['hospital_name'] ?? '')));
    if ($hpNmLow !== '' && $hpNmLow !== 'pvt hospital' && strpos($hpNmLow, 'walk-in') !== 0) {
        $hospNameIdMap[$hpNmLow] = (int)$hp['id'];
    }
}

$patientsPayload = [];
foreach ($patients as $pt) {
    $ltComp = '';
    $ltMode = '';
    $ltDate = '';
    $ltAmt = 0;
    $ltHosp = '';
    if (!empty($pt['last_tx'])) {
        $parts = explode('|', (string)$pt['last_tx']);
        $ltComp = (string)($parts[0] ?? '');
        $ltMode = (string)($parts[1] ?? '');
        $ltDate = (string)($parts[2] ?? '');
        $ltAmt = (int)($parts[3] ?? 0);
        $ltHosp = (string)($parts[4] ?? '');
    }
    $lrParts = !empty($pt['last_recv']) ? explode("\x1F", (string)$pt['last_recv']) : [];
    $lrBy = trim((string)($lrParts[0] ?? ''));
    $lrRel = trim((string)($lrParts[1] ?? ''));
    $lrPhone = trim((string)($lrParts[2] ?? ''));
    $lrHospId = (int)($lrParts[3] ?? 0);
    $lrHospName = trim((string)($lrParts[4] ?? ''));
    $effHosp = $ltHosp !== '' ? $ltHosp : ($lrHospName !== '' ? $lrHospName : (string)($pt['hospital_name'] ?? ''));
    $effHospId = (int)($pt['hospital_id'] ?? 0);
    $effHospLow = strtolower(trim($effHosp));
    $curHospLow = strtolower(trim((string)($pt['hospital_name'] ?? '')));
    if ($effHospId <= 0 || $curHospLow === 'pvt hospital' || strpos($curHospLow, 'walk-in') === 0) {
        if ($effHospLow !== '' && isset($hospNameIdMap[$effHospLow])) {
            $effHospId = $hospNameIdMap[$effHospLow];
        } elseif ($lrHospId > 0) {
            $effHospId = $lrHospId;
        }
    }
    $patientsPayload[] = [
        'id' => (int)$pt['id'],
        'code' => (string)$pt['patient_code'],
        'name' => (string)$pt['full_name'],
        'bg' => (string)$pt['blood_group'],
        'phone' => (string)($pt['contact_phone'] ?? ''),
        'age' => (int)($pt['age_years'] ?? 0),
        'gender' => (string)($pt['gender'] ?? 'Male'),
        'hospital_id' => $effHospId,
        'hospital_name' => $effHosp,
        'doctor' => (string)($pt['consultant_name'] ?? ''),
        'diagnosis' => (string)($pt['diagnosis'] ?? ''),
        'tx_count' => (int)($pt['tx_count'] ?? 0),
        'last_comp' => $ltComp,
        'last_mode' => $ltMode,
        'last_date' => $ltDate,
        'last_amt' => $ltAmt,
        'last_received_by' => $lrBy,
        'last_relation' => $lrRel,
        'last_recv_phone' => $lrPhone,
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
                <div class="fs-5 fw-bold text-dark">Party Sale / Stock (پارٹی / ہسپتال)</div>
                <div class="small text-muted mt-1">Pehle Party select karein — phir us Party se <strong>Party Stock In</strong>, <strong>Party Stock Out</strong> ya <strong>New PT (Issue + Report)</strong></div>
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
                    <?php foreach ($patientsPayload as $pt):
                        $hospTxt = ($pt['hospital_name'] !== '' && strcasecmp($pt['hospital_name'], 'PVT Hospital') !== 0 && strcasecmp($pt['hospital_name'], 'Walk-In / Direct Patient Sale') !== 0)
                            ? $pt['hospital_name'] : ($pt['hospital_name'] ?: '');
                        $lastTxt = '';
                        if ($pt['last_date'] !== '') {
                            $lastTxt = 'Last: ' . ($pt['last_comp'] ?: 'WB') . ' (' . $pt['last_mode'] . ') PKR ' . number_format($pt['last_amt'], 0) . ' [' . $pt['last_date'] . ']';
                        }
                    ?>
                    <option value="<?= (int)$pt['id'] ?>">
                        <?= e($pt['name']) ?> (<?= e(format_blood_group($pt['bg'])) ?>)<?= $pt['age'] > 0 ? ' • ' . (int)$pt['age'] . 'Y/' . e($pt['gender']) : '' ?><?= $hospTxt !== '' ? ' — ' . e($hospTxt) : '' ?><?= $lastTxt !== '' ? ' • ' . e($lastTxt) : '' ?><?= $pt['phone'] !== '' ? ' • ' . e($pt['phone']) : '' ?><?= $pt['due'] > 0 ? ' [Due: ' . format_money($pt['due']) . ']' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <button type="button" class="btn btn-blood w-100 fw-semibold" id="iwConfirmRegPt" onclick="if(window.iwProceedRegPt) window.iwProceedRegPt();">Continue with Selected Patient &rarr;</button>
            </div>
        </div>
        <div id="iwRegPtPreviewCard" class="mt-3 p-3 rounded border border-warning bg-warning-subtle bg-opacity-25 d-none"></div>
    </div>
</div>

<!-- STEP 2B: Party -> Select Party -> Party Stock In / Party Stock Out / New PT -->
<div id="iwStep2Party" class="bbms-card p-4 mb-3 d-none">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 fw-bold mb-0">Step 2: Party — Select Party (پارٹی منتخب کریں)</h2>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="iwGoStep(1)"><i class="bi bi-arrow-left me-1"></i>Back</button>
    </div>
    <div class="mb-4 iw-prominent-select">
        <label class="form-label fw-bold text-dark mb-1">Select Hospital / Regular Party *</label>
        <div class="row g-2 align-items-stretch">
            <div class="col-12 col-md-9">
                <select id="iwPartySelect" class="form-select form-select-lg border-2 border-dark fw-semibold" data-searchable="1">
                    <option value="">-- Search &amp; Select Party / Hospital --</option>
                    <option value="__custom__">+ Add New Party (نئی پارٹی شامل کریں)</option>
                    <?php foreach ($hospitals as $hp): ?>
                    <option value="<?= (int)$hp['id'] ?>">
                        <?= e($hp['hospital_name']) ?> [<?= e($hp['hospital_code']) ?>]<?= (float)$hp['due_balance'] > 0 ? ' — Due: ' . format_money($hp['due_balance']) : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-3">
                <button type="button" class="btn btn-primary fw-bold w-100 h-100" style="min-height:48px;" id="iwToggleAddPartyBtn">
                    <i class="bi bi-plus-circle me-1"></i>+ Add Party
                </button>
            </div>
        </div>
        <div id="iwQuickAddPartyBox" class="mt-2 p-2 rounded border border-primary bg-primary-subtle bg-opacity-10 d-none">
            <div class="row g-2 align-items-end">
                <div class="col-md-5">
                    <label class="form-label small fw-bold mb-1">New Party / Hospital Name *</label>
                    <input type="text" id="iwNewPartyName" class="form-control form-control-sm" placeholder="e.g. City Hospital / Al-Shifa Lab">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold mb-1">Phone (Optional)</label>
                    <input type="text" id="iwNewPartyPhone" class="form-control form-control-sm" placeholder="0300-...">
                </div>
                <div class="col-md-3 d-flex gap-1">
                    <button type="button" class="btn btn-sm btn-primary fw-bold flex-grow-1" id="iwSaveNewPartyBtn"><i class="bi bi-check2 me-1"></i>Save &amp; Select</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="iwCancelNewPartyBtn" title="Cancel"><i class="bi bi-x-lg"></i></button>
                </div>
            </div>
            <div id="iwQuickAddPartyErr" class="small text-danger fw-semibold mt-1 d-none"></div>
        </div>
        <div id="iwPartyDueInfo" class="small text-muted mt-1"></div>
    </div>
    <div class="row g-3">
        <div class="col-md-6">
            <div class="iw-choice-card" id="iwPartyStockIn">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-success-subtle text-success mb-2" style="width:48px;height:48px;">
                    <i class="bi bi-box-arrow-in-down fs-4"></i>
                </div>
                <div class="fs-5 fw-bold text-dark">Party Stock In (پارٹی سے اسٹاک ان / خریداری)</div>
                <div class="small text-muted mt-1">Selected Party / Blood Bank se bags Stock In (Bulk Buy page) mein darj karein</div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="iw-choice-card" id="iwPartyBulkSale">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-dark-subtle text-dark mb-2" style="width:48px;height:48px;">
                    <i class="bi bi-truck fs-4"></i>
                </div>
                <div class="fs-5 fw-bold text-dark">Party Stock Out (بغیر رپورٹ بلک سیل)</div>
                <div class="small text-muted mt-1">Selected Party ko seedha multiple bags Bulk Stock Out karein (Bulk Sale page par le jayega)</div>
            </div>
        </div>
        <div class="col-12">
            <div class="iw-choice-card" id="iwPartyNewPt">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger-subtle text-danger mb-2" style="width:48px;height:48px;">
                    <i class="bi bi-file-earmark-medical fs-4"></i>
                </div>
                <div class="fs-5 fw-bold text-dark">New PT — Patient ko Report ke Saath / Direct Bleed (رپورٹ کے مریض کو ایشو)</div>
                <div class="small text-muted mt-1">Patient ka naam (maslan Anisa) likhein — Stock ya Direct Bleed se Report Patient ke naam par aur Bill/Khata selected Party mein jayega</div>
            </div>
        </div>
    </div>
</div>

<!-- STEP 3: Issue From Stock vs Direct Bleed -> WB vs Components -->
<div id="iwStep3Mode" class="bbms-card p-4 mb-3 d-none">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h2 class="h5 fw-bold mb-0">Step 3: Issue Mode &amp; Product Type</h2>
            <div class="small text-muted mt-1" id="iwStep3Context"></div>
        </div>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="iwStep3Back"><i class="bi bi-arrow-left me-1"></i>Back</button>
    </div>
    <div class="row g-3">
        <div class="col-md-6">
            <div class="border rounded-3 p-3 h-100 bg-light-subtle">
                <div class="fw-bold fs-5 text-primary mb-2"><i class="bi bi-box-seam me-2"></i>Issue From Stock (اسٹاک سے)</div>
                <p class="small text-muted mb-3">Ready stock mein maujood bags mein se select karke issue karein:</p>
                <div class="d-grid gap-2">
                    <button type="button" class="btn btn-blood fw-semibold py-2" id="iwStockWb"><i class="bi bi-droplet-fill me-1"></i>Whole Blood / Blood Bags (WB / PCV) — <?= (int)$wbAvailCount ?> Bags Available &rarr;</button>
                    <button type="button" class="btn btn-outline-primary fw-semibold py-2" id="iwStockComp"><i class="bi bi-layers-fill me-1"></i>Components (PCV / FFP / PLT) — <?= (int)$compAvailCount ?> Bags Available &rarr;</button>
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
                <div id="iwBagList" class="d-flex flex-column gap-2"></div>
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
                        <div class="col-12 col-md-8" id="iwPtHospWrap">
                            <label class="form-label small fw-semibold mb-1">Attending Hospital <span class="text-muted fw-normal">(صرف رپورٹ کے لیے — Just for Report)</span></label>
                            <div class="d-flex gap-1 align-items-stretch" id="iwPtHospSelectRow">
                                <div class="flex-grow-1">
                                    <select name="hospital_id" id="iwPtHospital" class="form-select form-select-sm" data-searchable="1">
                                        <option value="0">Pvt / Walk-in</option>
                                        <option value="__custom__">+ Add New Hospital (نیا ہسپتال شامل کریں)</option>
                                        <?php foreach ($hospitals as $hp): ?>
                                        <option value="<?= (int)$hp['id'] ?>"><?= e($hp['hospital_name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <button type="button" class="btn btn-sm btn-outline-primary text-nowrap fw-semibold" id="iwToggleAddHospBtn" title="Add New Hospital">+ Add</button>
                            </div>
                            <div id="iwCustomHospWrap" class="mt-1 d-none">
                                <div class="input-group input-group-sm">
                                    <input type="text" name="custom_hospital_name" id="iwCustomHospName" class="form-control form-control-sm border-primary" placeholder="Type Hospital Name (e.g. Cheema Hospital)">
                                    <button type="button" id="iwSaveCustomHospBtn" class="btn btn-primary fw-semibold">+ Save</button>
                                    <button type="button" id="iwCancelCustomHospBtn" class="btn btn-outline-secondary" title="Cancel"><i class="bi bi-x-lg"></i></button>
                                </div>
                                <div id="iwCustomHospErr" class="small text-danger fw-semibold mt-1 d-none"></div>
                            </div>
                        </div>
                    </div>
                    <details class="mt-2">
                        <summary class="small text-muted fw-semibold" style="cursor:pointer;">Optional Notes (Phone / Doctor / Diagnosis / Remarks)</summary>
                        <div class="row g-2 mt-1">
                            <div class="col-6 col-md-3">
                                <label class="form-label small fw-semibold mb-0">Patient Phone</label>
                                <input type="text" name="new_patient_phone" id="iwPtPhone" class="form-control form-control-sm" placeholder="0300-...">
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label small fw-semibold mb-0">Doctor</label>
                                <input type="text" name="doctor_name" id="iwPtDoctor" class="form-control form-control-sm" placeholder="Physician">
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label small fw-semibold mb-0">Diagnosis</label>
                                <input type="text" name="new_diagnosis" id="iwPtDiagnosis" class="form-control form-control-sm" placeholder="e.g. Surgery">
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label small fw-semibold mb-0">Remarks</label>
                                <input type="text" name="notes" id="iwPtNotes" class="form-control form-control-sm" placeholder="Optional note">
                            </div>
                        </div>
                    </details>
                </div>
            </div>

            <!-- Donor Detail Card -->
            <div class="bbms-card p-3 mb-3 border-primary-subtle">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                    <span class="fw-bold text-dark"><i class="bi bi-heart-pulse text-danger me-1"></i>Donor Detail (ڈونر اور بیگ کی تفصیل)</span>
                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 d-none" id="iwBtnCopyDonorAll" title="Copy Bag #1 Donor Name, Age &amp; Sex to remaining selected bags">
                        <i class="bi bi-files me-1"></i>Copy #1 &rarr; All
                    </button>
                </div>
                <div id="iwDonorRowsBox" class="small text-muted">Select bag(s) from the left to see / edit Donor &amp; Bag details.</div>
                <div class="row g-2 mt-2 pt-2 border-top">
                    <div class="col-4">
                        <label class="form-label small fw-semibold mb-0">Received By</label>
                        <input type="text" name="received_by" id="iwRecvName" class="form-control form-control-sm" placeholder="Blank = Patient">
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold mb-0">Relation</label>
                        <input type="text" name="receiver_relation" id="iwRecvRel" class="form-control form-control-sm" placeholder="e.g. Son">
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold mb-0">Receiver Phone</label>
                        <input type="text" name="receiver_phone" id="iwRecvPhone" class="form-control form-control-sm" placeholder="0300-...">
                    </div>
                </div>
                <div class="mt-2 pt-2 border-top">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <?php if (!empty($consumables)): ?>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-1 px-2 fw-semibold" id="iwToggleConsBtn">
                                <i class="bi bi-box2-heart text-primary me-1"></i>Consumables Used (Optional)
                                <span class="badge bg-primary d-none ms-1" id="iwConsBadge">0</span>
                            </button>
                            <?php endif; ?>
                        </div>
                        <div class="btn-group btn-group-sm" role="group">
                            <input type="radio" class="btn-check" name="crossmatch_mode" id="iwXmCompat" value="compatible" checked>
                            <label class="btn btn-sm btn-outline-success fw-semibold" for="iwXmCompat">
                                <i class="bi bi-check2-circle me-1"></i>Cross Match Compatible
                            </label>
                            <input type="radio" class="btn-check" name="crossmatch_mode" id="iwXmWithout" value="without">
                            <label class="btn btn-sm btn-outline-warning fw-semibold text-dark" for="iwXmWithout">
                                <i class="bi bi-exclamation-circle me-1"></i>Without Cross Match
                            </label>
                        </div>
                    </div>
                    <?php if (!empty($consumables)): ?>
                    <div class="row g-2 mt-2 d-none" id="iwConsBox">
                        <?php foreach ($consumables as $ci):
                            $cId = (int)$ci['id'];
                            $cQty = (int)$ci['quantity'];
                        ?>
                        <div class="col-6 col-sm-4">
                            <div class="border rounded p-1 bg-light-subtle text-center">
                                <div class="text-truncate fw-semibold" style="font-size:0.72rem;" title="<?= e($ci['item_name']) ?>"><?= e($ci['item_name']) ?> (<?= $cQty ?>)</div>
                                <input type="number" name="consumable_qty[<?= $cId ?>]" class="form-control form-control-sm text-center py-0 iw-cons-in" value="0" min="0" max="<?= max(0, $cQty) ?>">
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="alert alert-danger py-2 px-3 small fw-semibold d-none mb-2" id="iwCompatWarn"></div>

            <div class="bbms-card p-3">
                <div class="fw-bold text-dark mb-2"><i class="bi bi-cash-coin text-success me-1"></i>Billing &amp; Payment (بلنگ)</div>
                <div class="row g-2 mb-2">
                    <div class="col-4">
                        <label class="form-label small fw-semibold mb-1">Selected Bags</label>
                        <div class="form-control form-control-sm bg-light fw-bold text-primary" id="iwSelCount">0</div>
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold mb-1">Net / Bill Total (PKR) *</label>
                        <input type="number" step="0.01" min="0" name="custom_total_amount" id="iwBillTotal" class="form-control form-control-sm fw-bold text-start" value="" placeholder="Enter Amount" required>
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
                        <input type="number" step="0.01" min="0" name="paid_amount" id="iwPaid" class="form-control form-control-sm fw-bold" value="" placeholder="0">
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold mb-1">Due / Balance</label>
                        <div class="form-control form-control-sm bg-light fw-bold text-danger" id="iwDueDisplay">0.00</div>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1">Ref By (Optional)</label>
                        <input type="text" name="ref_by" class="form-control form-control-sm" placeholder="Dr / Referral">
                    </div>
                    <div class="col-6">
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
    const BG_CHOICES = <?= json_encode(array_map(fn($bg) => ['val' => $bg, 'label' => format_blood_group($bg)], array_merge($bloodGroups, ['FFP'])), JSON_UNESCAPED_UNICODE) ?>;
    const COMPAT_MAP = <?= json_encode(bbms_compatibility_map(), JSON_UNESCAPED_UNICODE) ?>;
    const CSRF_TOKEN = <?= json_encode(csrf_token(), JSON_UNESCAPED_UNICODE) ?>;
    const DIRECT_BLEED_URL = <?= json_encode(url('pages/direct_donor_issue.php')) ?>;
    const BULK_SALE_URL = <?= json_encode(url('pages/bulk_sale.php')) ?>;
    const STOCK_PURCHASE_URL = <?= json_encode(url('pages/stock_purchase.php')) ?>;
    const BG_LABEL = {};
    BG_CHOICES.forEach((b) => { BG_LABEL[b.val] = b.label; });
    const fmtBg = (bg) => BG_LABEL[bg] || bg;
    const escHtml = (s) => String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

    const state = {
        step: 1,
        flow: '',       // 'open' | 'party'
        subFlow: '',    // 'new_pt' | 'reg_pt'
        patientId: 0,
        partyId: 0,
        compMode: 'wb', // 'wb' | 'comp'
        selectedUnits: new Set(),
        paidEdited: false,
        totalEdited: false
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
        try {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        } catch (err) {
            window.scrollTo(0, 0);
        }
    };

    document.querySelectorAll('.iw-step-pill').forEach((el) => {
        el.style.cursor = 'pointer';
        el.addEventListener('click', () => {
            const g = parseInt(el.dataset.goto || '0', 10);
            if (g > 0 && g < state.step) window.iwGoStep(g);
        });
    });

    function updateStep3Context() {
        const ctxEl = $('iwStep3Context');
        if (!ctxEl) return;
        if (state.flow === 'open' && state.subFlow === 'new_pt') {
            ctxEl.innerHTML = '<span class="badge bg-danger me-1">Open PT</span> <strong>New Patient</strong>';
        } else if (state.flow === 'open' && state.subFlow === 'reg_pt') {
            const pt = PATIENTS.find((p) => p.id === state.patientId);
            ctxEl.innerHTML = pt
                ? ('<span class="badge bg-warning text-dark me-1">Regular PT</span> <strong>' + escHtml(pt.name) + '</strong> <span class="badge bg-danger">' + escHtml(fmtBg(pt.bg)) + '</span>' + (pt.hospital_name ? ' &bull; ' + escHtml(pt.hospital_name) : ''))
                : 'Open PT → Regular PT';
        } else if (state.flow === 'party') {
            const hp = HOSPITALS.find((h) => h.id === state.partyId);
            ctxEl.innerHTML = '<span class="badge bg-primary me-1">Party Sale</span> <strong>' + escHtml(hp ? hp.name : '') + '</strong> → New PT';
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
        const box = $('iwRegPtPickerBox');
        box.classList.remove('d-none');
        try {
            box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        } catch (err) {}
    });

    function buildPtInfoHtml(pt, includeProceedBtn) {
        if (!pt) return '';
        const ageSex = (pt.age > 0 ? pt.age + 'Y / ' : '') + (pt.gender || '');
        const lastLine = pt.last_date
            ? '<span class="badge bg-info-subtle text-dark border ms-1">Last: ' + escHtml(pt.last_comp || 'WB') + ' &bull; ' + escHtml(pt.last_mode) + ' &bull; PKR ' + Number(pt.last_amt || 0).toLocaleString() + ' (' + escHtml(pt.last_date) + ')</span>'
            : '<span class="text-muted ms-1">No previous issue record</span>';
        const recvTxt = pt.last_received_by
            ? ' <span class="badge bg-success-subtle text-dark border ms-1">Recv: ' + escHtml(pt.last_received_by) + (pt.last_relation ? ' (' + escHtml(pt.last_relation) + ')' : '') + '</span>'
            : '';
        const btnHtml = includeProceedBtn
            ? '<div class="mt-2 pt-2 border-top border-warning-subtle"><button type="button" class="btn btn-blood btn-sm w-100 fw-semibold" onclick="if(window.iwProceedRegPt) window.iwProceedRegPt();">Proceed with ' + escHtml(pt.name) + ' &rarr;</button></div>'
            : '';
        return '<div class="d-flex justify-content-between align-items-start flex-wrap gap-2">'
            + '<div>'
            + '<div class="fw-bold text-dark fs-6">' + escHtml(pt.name)
            + ' <span class="badge bg-danger ms-1">' + escHtml(fmtBg(pt.bg)) + '</span>'
            + (ageSex ? ' <span class="badge bg-light text-dark border ms-1">' + escHtml(ageSex) + '</span>' : '')
            + (pt.tx_count > 0 ? ' <span class="badge bg-secondary ms-1">' + pt.tx_count + ' Visit(s)</span>' : '')
            + '</div>'
            + '<div class="small text-dark mt-1">'
            + (pt.hospital_name ? '<i class="bi bi-hospital me-1 text-primary"></i><strong>Hospital:</strong> ' + escHtml(pt.hospital_name) : '')
            + (pt.phone ? ' &bull; <i class="bi bi-telephone me-1"></i>' + escHtml(pt.phone) : '')
            + (pt.diagnosis && pt.diagnosis !== 'Blood Transfusion' ? ' &bull; <strong>Note:</strong> ' + escHtml(pt.diagnosis) : '')
            + '</div>'
            + '<div class="small mt-1">' + lastLine + recvTxt + '</div>'
            + '</div>'
            + (pt.due > 0 ? '<div class="text-end"><span class="badge bg-danger">Due: PKR ' + pt.due.toFixed(2) + '</span></div>' : '')
            + '</div>'
            + btnHtml;
    }

    $('iwRegPtSelect').addEventListener('change', () => {
        const pid = parseInt($('iwRegPtSelect').value || '0', 10);
        const pt = PATIENTS.find((p) => p.id === pid);
        const card = $('iwRegPtPreviewCard');
        if (card) {
            if (pt) {
                card.innerHTML = buildPtInfoHtml(pt, true);
                card.classList.remove('d-none');
            } else {
                card.innerHTML = '';
                card.classList.add('d-none');
            }
        }
    });

    window.iwProceedRegPt = function () {
        const pid = parseInt(($('iwRegPtSelect') ? $('iwRegPtSelect').value : '') || '0', 10);
        if (!pid) {
            alert('Please select a Regular Patient first.');
            return;
        }
        state.flow = 'open';
        state.subFlow = 'reg_pt';
        state.patientId = pid;
        iwGoStep(3);
    };

    $('iwConfirmRegPt').addEventListener('click', () => {
        window.iwProceedRegPt();
    });

    const addBox = $('iwQuickAddPartyBox');
    const errBox = $('iwQuickAddPartyErr');
    const showAddBox = (open) => {
        if (!addBox) return;
        addBox.classList.toggle('d-none', !open);
        if (errBox) {
            errBox.classList.add('d-none');
            errBox.textContent = '';
        }
        if (open && $('iwNewPartyName')) {
            $('iwNewPartyName').focus();
        }
    };

    $('iwPartySelect').addEventListener('change', () => {
        const rawVal = $('iwPartySelect').value || '';
        if (rawVal === '__custom__') {
            state.partyId = 0;
            $('iwPartyDueInfo').textContent = '';
            showAddBox(true);
            return;
        }
        showAddBox(false);
        const hid = parseInt(rawVal || '0', 10);
        state.partyId = hid;
        const hp = HOSPITALS.find((h) => h.id === hid);
        $('iwPartyDueInfo').textContent = hp ? ('Selected: ' + hp.name + (hp.due > 0 ? ' | Current Due: PKR ' + hp.due.toFixed(2) : '')) : '';
    });

    if ($('iwToggleAddPartyBtn')) {
        $('iwToggleAddPartyBtn').addEventListener('click', () => showAddBox(addBox.classList.contains('d-none')));
        $('iwCancelNewPartyBtn').addEventListener('click', () => {
            if ($('iwPartySelect').value === '__custom__') {
                $('iwPartySelect').value = '';
                $('iwPartySelect').dispatchEvent(new Event('bbms:sync'));
            }
            showAddBox(false);
        });
        $('iwSaveNewPartyBtn').addEventListener('click', async () => {
            const name = ($('iwNewPartyName').value || '').trim();
            const phone = ($('iwNewPartyPhone').value || '').trim();
            if (!name) {
                errBox.textContent = 'Party / Hospital Name likhein.';
                errBox.classList.remove('d-none');
                $('iwNewPartyName').focus();
                return;
            }
            const btn = $('iwSaveNewPartyBtn');
            btn.disabled = true;
            errBox.classList.add('d-none');
            try {
                const fd = new FormData();
                fd.append('csrf_token', CSRF_TOKEN);
                fd.append('action', 'quick_add_hospital');
                fd.append('hospital_name', name);
                fd.append('hospital_phone', phone);
                const resp = await fetch(window.location.pathname, { method: 'POST', body: fd });
                const data = await resp.json();
                if (!resp.ok || !data.ok) {
                    throw new Error(data.error || 'Could not add party.');
                }
                const newId = Number(data.id);
                let hpObj = HOSPITALS.find((h) => h.id === newId);
                if (!hpObj) {
                    hpObj = { id: newId, code: data.hospital_code || '', name: data.hospital_name || name, phone: data.phone || '', due: 0 };
                    HOSPITALS.push(hpObj);
                    const opt1 = document.createElement('option');
                    opt1.value = String(newId);
                    opt1.textContent = hpObj.name + (hpObj.code ? ' [' + hpObj.code + ']' : '');
                    $('iwPartySelect').appendChild(opt1);
                    const opt2 = document.createElement('option');
                    opt2.value = String(newId);
                    opt2.textContent = hpObj.name;
                    $('iwPtHospital').appendChild(opt2);
                }
                $('iwPartySelect').value = String(newId);
                $('iwPartySelect').dispatchEvent(new Event('change', { bubbles: true }));
                $('iwPartySelect').dispatchEvent(new Event('bbms:sync'));
                $('iwNewPartyName').value = '';
                $('iwNewPartyPhone').value = '';
                showAddBox(false);
            } catch (ex) {
                errBox.textContent = ex.message || 'Error saving party.';
                errBox.classList.remove('d-none');
            } finally {
                btn.disabled = false;
            }
        });
    }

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

    $('iwPartyStockIn').addEventListener('click', () => {
        const hid = parseInt($('iwPartySelect').value || '0', 10);
        if (!hid) {
            alert('Pehle Party / Hospital select karein.');
            return;
        }
        const hp = HOSPITALS.find((h) => h.id === hid);
        const params = new URLSearchParams();
        params.set('party_id', String(hid));
        if (hp && hp.name) params.set('supplier_name', hp.name);
        window.location.href = STOCK_PURCHASE_URL + '?' + params.toString();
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

    function goDirectBleed(bleedMode) {
        const params = new URLSearchParams();
        params.set('from_wizard', '1');
        if (bleedMode) params.set('bleed_mode', bleedMode);
        if (state.flow === 'party' && state.partyId > 0) {
            params.set('bill_party_hospital_id', String(state.partyId));
        }
        if (state.flow === 'open' && state.subFlow === 'reg_pt' && state.patientId > 0) {
            params.set('mode', 'existing');
            params.set('patient_id', String(state.patientId));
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
    $('iwBleedWb').addEventListener('click', () => goDirectBleed('wb'));
    $('iwBleedComp').addEventListener('click', () => goDirectBleed('comp'));

    function setupStep4() {
        state.selectedUnits.clear();
        state.paidEdited = false;
        state.totalEdited = false;
        $('iwBillTotal').value = '';
        $('iwPaid').value = '';
        $('iwBagFilterLabel').textContent = state.compMode === 'wb' ? 'Whole Blood (WB / PCV)' : 'Components (PCV/FFP/PLT)';

        if (state.flow === 'open' && state.subFlow === 'reg_pt') {
            const pt = PATIENTS.find((p) => p.id === state.patientId);
            $('iwPostPatientMode').value = 'existing';
            $('iwPostExistingPt').value = 'P:' + state.patientId;
            $('iwPostBillParty').value = '0';
            $('iwNewPtFields').classList.remove('d-none');
            $('iwPtName').required = true;
            if (pt) {
                $('iwPtName').value = pt.name || '';
                $('iwPtAge').value = pt.age > 0 ? String(pt.age) : '';
                $('iwPtGender').value = pt.gender || 'Male';
                $('iwPtBg').value = pt.bg || '';
                let targetHospId = pt.hospital_id > 0 ? String(pt.hospital_id) : '0';
                const hospSelEl = $('iwPtHospital');
                if (hospSelEl) {
                    const hasOpt = targetHospId !== '0' && hospSelEl.querySelector('option[value="' + targetHospId + '"]');
                    if (!hasOpt && pt.hospital_name) {
                        const nmLow = pt.hospital_name.trim().toLowerCase();
                        const matched = HOSPITALS.find((h) => (h.name || '').trim().toLowerCase() === nmLow);
                        if (matched) targetHospId = String(matched.id);
                    }
                    hospSelEl.value = hospSelEl.querySelector('option[value="' + targetHospId + '"]') ? targetHospId : '0';
                    hospSelEl.dispatchEvent(new Event('change', { bubbles: true }));
                    hospSelEl.dispatchEvent(new Event('bbms:sync'));
                }
                if ($('iwPtPhone')) $('iwPtPhone').value = pt.phone || '';
                if ($('iwPtDoctor')) $('iwPtDoctor').value = pt.doctor || '';
                if ($('iwPtDiagnosis')) $('iwPtDiagnosis').value = (pt.diagnosis && pt.diagnosis !== 'Blood Transfusion') ? pt.diagnosis : '';
                if ($('iwRecvName')) $('iwRecvName').value = pt.last_received_by || '';
                if ($('iwRecvRel')) $('iwRecvRel').value = pt.last_relation || '';
                if ($('iwRecvPhone')) $('iwRecvPhone').value = pt.last_recv_phone || pt.phone || '';
            }
            $('iwRegPtSummary').classList.remove('d-none');
            $('iwRegPtSummary').innerHTML = buildPtInfoHtml(pt, false);
            $('iwBillPartyBanner').classList.add('d-none');
            $('iwContextBadge').textContent = 'Regular PT (Editable Khata)';
        } else if (state.flow === 'party') {
            const hp = HOSPITALS.find((h) => h.id === state.partyId);
            $('iwPostPatientMode').value = 'new';
            $('iwPostExistingPt').value = '';
            $('iwPostBillParty').value = String(state.partyId);
            $('iwNewPtFields').classList.remove('d-none');
            $('iwPtName').required = true;
            $('iwPtName').value = '';
            $('iwPtAge').value = '';
            $('iwPtGender').value = 'Male';
            $('iwPtBg').value = '';
            if ($('iwPtPhone')) $('iwPtPhone').value = '';
            if ($('iwPtDoctor')) $('iwPtDoctor').value = '';
            if ($('iwPtDiagnosis')) $('iwPtDiagnosis').value = '';
            if ($('iwRecvName')) $('iwRecvName').value = '';
            if ($('iwRecvRel')) $('iwRecvRel').value = '';
            if ($('iwRecvPhone')) $('iwRecvPhone').value = '';
            $('iwRegPtSummary').classList.add('d-none');
            $('iwBillPartyBanner').classList.remove('d-none');
            $('iwBillPartyBanner').innerHTML = '<i class="bi bi-journal-check me-1"></i>Bill &amp; Khata Party: <strong>' + (hp ? hp.name : '') + '</strong> (رپورٹ نیچے لکھے مریض کے نام پر بنے گی)';
            $('iwPtHospital').value = '0';
            $('iwPtHospital').dispatchEvent(new Event('change', { bubbles: true }));
            $('iwPtHospital').dispatchEvent(new Event('bbms:sync'));
            $('iwContextBadge').textContent = 'Party Sale → New PT';
        } else {
            $('iwPostPatientMode').value = 'new';
            $('iwPostExistingPt').value = '';
            $('iwPostBillParty').value = '0';
            $('iwNewPtFields').classList.remove('d-none');
            $('iwPtName').required = true;
            $('iwPtName').value = '';
            $('iwPtAge').value = '';
            $('iwPtGender').value = 'Male';
            $('iwPtBg').value = '';
            $('iwPtHospital').value = '0';
            $('iwPtHospital').dispatchEvent(new Event('change', { bubbles: true }));
            $('iwPtHospital').dispatchEvent(new Event('bbms:sync'));
            if ($('iwPtPhone')) $('iwPtPhone').value = '';
            if ($('iwPtDoctor')) $('iwPtDoctor').value = '';
            if ($('iwPtDiagnosis')) $('iwPtDiagnosis').value = '';
            if ($('iwRecvName')) $('iwRecvName').value = '';
            if ($('iwRecvRel')) $('iwRecvRel').value = '';
            if ($('iwRecvPhone')) $('iwRecvPhone').value = '';
            $('iwRegPtSummary').classList.add('d-none');
            $('iwBillPartyBanner').classList.add('d-none');
            $('iwContextBadge').textContent = 'Open PT → New PT';
        }

        expandedGroups.clear();
        if (state.compMode === 'comp') {
            ['A +ve', 'B +ve', 'O +ve', 'AB +ve', 'A -ve', 'B -ve', 'O -ve', 'AB -ve'].forEach((bg) => {
                if (UNITS.some((u) => !u.is_wb && !['FFP', 'PLS'].includes(u.comp) && u.bg === bg)) {
                    expandedGroups.add(bg);
                }
            });
            if (UNITS.some((u) => !u.is_wb && (['FFP', 'PLS'].includes(u.comp) || u.bg === 'FFP'))) {
                expandedGroups.add('FFP');
            }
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
            if (state.compMode === 'wb' && !u.is_blood) return false;
            if (state.compMode === 'comp' && !u.is_comp) return false;
            if (bgF && u.bg !== bgF) return false;
            if (q && !(u.bag_no.toLowerCase().includes(q) || u.bg.toLowerCase().includes(q) || fmtBg(u.bg).toLowerCase().includes(q) || u.donor_name.toLowerCase().includes(q) || u.source.toLowerCase().includes(q) || u.comp.toLowerCase().includes(q))) return false;
            return true;
        });

        const groupOrder = [
            { key: 'A+', label: 'A +ve', isNeg: false },
            { key: 'B+', label: 'B +ve', isNeg: false },
            { key: 'O+', label: 'O +ve', isNeg: false },
            { key: 'AB+', label: 'AB +ve', isNeg: false },
            { key: 'A-', label: 'A -ve', isNeg: true },
            { key: 'B-', label: 'B -ve', isNeg: true },
            { key: 'O-', label: 'O -ve', isNeg: true },
            { key: 'AB-', label: 'AB -ve', isNeg: true },
        ];
        const buckets = [];
        groupOrder.forEach((g) => {
            const rows = filtered.filter((u) => u.bg === g.key && (state.compMode === 'wb' || !['FFP', 'PLS'].includes(u.comp)));
            if (!bgF || bgF === g.key) {
                buckets.push({ key: g.key, label: g.label, isNeg: g.isNeg, isFfp: false, rows });
            }
        });
        if (state.compMode === 'comp') {
            const ffpRows = filtered.filter((u) => ['FFP', 'PLS'].includes(u.comp) || u.bg === 'FFP');
            buckets.push({ key: 'FFP', label: 'FFP (Fresh Frozen Plasma)', isNeg: false, isFfp: true, rows: ffpRows });
        }

        const forceOpen = (q !== '' || bgF !== '' || allExpanded);
        buckets.forEach((bk) => {
            const isOpen = forceOpen || expandedGroups.has(bk.key);
            const hdrBg = bk.isFfp ? 'bg-info-subtle border-info' : (bk.isNeg ? 'bg-primary-subtle border-primary' : 'bg-danger-subtle border-danger');
            const badgeCls = bk.isFfp ? 'bg-info text-dark' : (bk.isNeg ? 'bg-primary' : 'bg-danger');
            const selInBk = bk.rows.filter((u) => state.selectedUnits.has(u.id)).length;

            const card = document.createElement('div');
            card.className = 'border rounded shadow-sm';
            card.style.flexShrink = '0';
            if (bk.rows.length === 0) card.style.opacity = '0.55';

            const hdr = document.createElement('div');
            hdr.className = hdrBg + ' px-2 py-2 d-flex justify-content-between align-items-center rounded-top';
            hdr.style.cursor = 'pointer';
            hdr.innerHTML =
                '<div class="d-flex align-items-center gap-2 flex-wrap">'
                + '<span class="badge ' + badgeCls + ' fs-6">' + bk.label + '</span>'
                + '<span class="small fw-bold text-dark">' + bk.rows.length + ' Bag' + (bk.rows.length === 1 ? '' : 's') + '</span>'
                + (selInBk > 0 ? '<span class="badge bg-success">' + selInBk + ' Selected</span>' : '')
                + '</div>'
                + '<span class="btn btn-sm btn-light py-0 px-2 fw-semibold">' + (isOpen ? 'Close ▲' : 'Open ▼') + '</span>';
            hdr.addEventListener('click', () => {
                if (allExpanded) {
                    allExpanded = false;
                    $('iwBtnExpandAll').innerHTML = '<i class="bi bi-arrows-expand me-1"></i>Expand All';
                }
                if (expandedGroups.has(bk.key)) {
                    expandedGroups.delete(bk.key);
                } else {
                    expandedGroups.clear();
                    expandedGroups.add(bk.key);
                }
                renderBagList();
            });
            card.appendChild(hdr);

            if (isOpen) {
                const body = document.createElement('div');
                body.className = 'p-2 bg-white border-top rounded-bottom';
                if (!bk.rows.length) {
                    body.innerHTML = '<div class="text-muted small text-center py-2">No bags available</div>';
                } else {
                    const grid = document.createElement('div');
                    grid.className = 'row g-2';
                    bk.rows.forEach((u) => {
                        const checked = state.selectedUnits.has(u.id);
                        const col = document.createElement('div');
                        col.className = 'col-12 col-xl-6';
                        const div = document.createElement('div');
                        div.className = 'iw-bag-row h-100 d-flex align-items-start gap-2 py-2 px-2' + (checked ? ' selected' : '');
                        div.style.overflow = 'hidden';
                        const subText = (u.donor_name ? 'Donor: ' + u.donor_name : (u.source || 'Stock')) + ' • ' + u.screening + ' • Exp: ' + u.exp;
                        div.innerHTML =
                            '<input type="checkbox" class="form-check-input mt-1 flex-shrink-0" ' + (checked ? 'checked' : '') + '>'
                            + '<div style="min-width:0;flex:1 1 auto;">'
                            + '<div class="d-flex justify-content-between align-items-center gap-1 flex-wrap">'
                            + '<div class="fw-bold small text-dark text-truncate" style="max-width:100%;">Bag #' + escHtml(u.bag_no || 'No Bag #') + ' <span class="badge bg-danger ms-1">' + escHtml(fmtBg(u.bg)) + '</span> <span class="badge bg-secondary-subtle text-dark">' + escHtml(u.comp) + (u.vol_ml > 0 ? ' ' + u.vol_ml + 'mL' : '') + '</span></div>'
                            + '<span class="fw-bold small text-success text-nowrap flex-shrink-0">PKR ' + u.price.toFixed(0) + '</span>'
                            + '</div>'
                            + '<div class="text-muted text-truncate mt-1" style="font-size:0.72rem;" title="' + escHtml(subText) + '">' + escHtml(subText) + '</div>'
                            + '</div>';
                        div.addEventListener('click', () => {
                            if (state.selectedUnits.has(u.id)) state.selectedUnits.delete(u.id);
                            else state.selectedUnits.add(u.id);
                            renderBagList();
                            recalcBilling();
                        });
                        col.appendChild(div);
                        grid.appendChild(col);
                    });
                    body.appendChild(grid);
                }
                card.appendChild(body);
            }
            list.appendChild(card);
        });
    }

    const COMP_CHOICES = [
        { val: 'F.W.B', label: 'Whole Blood (F.W.B)' },
        { val: 'PCV', label: 'PCV (Packed Cell)' },
        { val: 'FFP', label: 'FFP (Plasma)' },
        { val: 'PLT', label: 'Platelets (PLT)' },
        { val: 'Other', label: 'Other' },
    ];
    const donorDrafts = {};
    function saveDonorDrafts() {
        const box = $('iwDonorRowsBox');
        if (!box) return;
        box.querySelectorAll('[data-iw-unit-card]').forEach((card) => {
            const uid = card.getAttribute('data-iw-unit-card');
            donorDrafts[uid] = {
                donor_name: (card.querySelector('.iw-ov-name') || {}).value || '',
                donor_age: (card.querySelector('.iw-ov-age') || {}).value || '',
                donor_sex: (card.querySelector('.iw-ov-sex') || {}).value || 'Male',
                donor_bg: (card.querySelector('.iw-ov-bg') || {}).value || '',
                comp: (card.querySelector('.iw-ov-comp') || {}).value || 'F.W.B',
                vol_ml: (card.querySelector('.iw-ov-vol') || {}).value || '',
                bag_no: (card.querySelector('.iw-ov-bag') || {}).value || '',
            };
        });
    }

    function checkCompat() {
        const warn = $('iwCompatWarn');
        if (!warn) return true;
        let pBg = '';
        if (state.flow === 'open' && state.subFlow === 'reg_pt') {
            const pt = PATIENTS.find((p) => p.id === state.patientId);
            pBg = pt ? (pt.bg || '') : '';
        } else {
            pBg = ($('iwPtBg').value || '').toUpperCase().trim();
        }
        if (!pBg || pBg === 'FFP' || !COMPAT_MAP[pBg]) {
            warn.classList.add('d-none');
            warn.textContent = '';
            return true;
        }
        const allowed = COMPAT_MAP[pBg].map((x) => x.toUpperCase());
        const bad = [];
        $('iwDonorRowsBox').querySelectorAll('[data-iw-unit-card]').forEach((card, idx) => {
            const dBg = ((card.querySelector('.iw-ov-bg') || {}).value || '').toUpperCase().trim();
            if (dBg && dBg !== 'FFP' && !allowed.includes(dBg)) {
                bad.push('Bag #' + (idx + 1) + ' (' + fmtBg(dBg) + ')');
            }
        });
        if (bad.length > 0) {
            warn.textContent = 'Incompatible Blood Group! Patient (' + fmtBg(pBg) + ') cannot receive: ' + bad.join(', ') + '. Allowed: ' + allowed.map(fmtBg).join(', ');
            warn.classList.remove('d-none');
            return false;
        }
        warn.classList.add('d-none');
        warn.textContent = '';
        return true;
    }

    function recalcBilling() {
        saveDonorDrafts();
        const box = $('iwDonorRowsBox');
        box.innerHTML = '';
        let total = 0;
        let count = 0;
        if ($('iwBtnCopyDonorAll')) {
            $('iwBtnCopyDonorAll').classList.toggle('d-none', state.selectedUnits.size < 2);
        }
        if (state.selectedUnits.size === 0) {
            box.innerHTML =
                '<div class="small text-primary fw-semibold mb-2"><i class="bi bi-arrow-left-circle me-1"></i>Left side se bag(s) select karein — Donor, Age, Gender, Blood Group, Type aur Bag # khud fill aur editable ho jayenge:</div>'
                + '<div class="row g-2 opacity-75">'
                + '<div class="col-12 col-sm-5"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Donor Name *</label><input type="text" class="form-control form-control-sm" placeholder="Select bag to fill" disabled></div>'
                + '<div class="col-4 col-sm-2"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Age (Y)</label><input type="text" class="form-control form-control-sm" placeholder="--" disabled></div>'
                + '<div class="col-4 col-sm-2"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Sex</label><select class="form-select form-select-sm" disabled><option>Male / Female</option></select></div>'
                + '<div class="col-4 col-sm-3"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Blood Group *</label><select class="form-select form-select-sm" disabled><option>Group</option></select></div>'
                + '<div class="col-12 col-sm-5"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Type / Component *</label><select class="form-select form-select-sm" disabled><option>F.W.B / PCV / FFP / PLT</option></select></div>'
                + '<div class="col-6 col-sm-3"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Issue Qty (mL)</label><input type="text" class="form-control form-control-sm" placeholder="Blank = 1 Pint" disabled></div>'
                + '<div class="col-6 col-sm-4"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Blood Bag # *</label><input type="text" class="form-control form-control-sm" placeholder="Bag #" disabled></div>'
                + '</div>';
        }
        state.selectedUnits.forEach((uid) => {
            const u = UNITS.find((x) => x.id === uid);
            if (!u) return;
            count++;
            total += u.price;
            const dr = donorDrafts[String(u.id)] || {};
            const defaultComp = (u.comp === 'RBC' || u.comp === 'PRBC') ? 'PCV' : ((u.comp === 'FFP' || u.comp === 'PLS') ? 'FFP' : (u.comp === 'PLT' ? 'PLT' : 'F.W.B'));
            const dName = dr.donor_name !== undefined ? dr.donor_name : (u.donor_name || '');
            const dAge = dr.donor_age !== undefined ? dr.donor_age : (u.donor_age || '');
            const dSex = (dr.donor_sex !== undefined && dr.donor_sex !== '') ? dr.donor_sex : (u.donor_sex || 'Male');
            const dBg = (dr.donor_bg !== undefined && dr.donor_bg !== '') ? dr.donor_bg : u.bg;
            const dComp = (dr.comp !== undefined && dr.comp !== '') ? dr.comp : defaultComp;
            const dVol = dr.vol_ml !== undefined ? dr.vol_ml : '';
            const dBag = dr.bag_no !== undefined ? dr.bag_no : (u.bag_no || '');

            const bgOpts = BG_CHOICES.map((o) => '<option value="' + escHtml(o.val) + '"' + (o.val === dBg ? ' selected' : '') + '>' + escHtml(o.label) + '</option>').join('');
            const compOpts = COMP_CHOICES.map((o) => '<option value="' + escHtml(o.val) + '"' + (o.val === dComp ? ' selected' : '') + '>' + escHtml(o.label) + '</option>').join('');

            const card = document.createElement('div');
            card.className = 'border rounded p-2 mb-2 bg-light-subtle';
            card.setAttribute('data-iw-unit-card', String(u.id));
            card.innerHTML =
                '<input type="hidden" name="unit_ids[]" value="' + u.id + '">'
                + '<div class="d-flex justify-content-between align-items-center mb-1">'
                + '<span class="badge bg-dark">Donor / Bag #' + count + ' (' + escHtml(u.comp) + ')</span>'
                + '<button type="button" class="btn btn-sm btn-outline-danger py-0 px-2 iw-rm-unit" data-uid="' + u.id + '"><i class="bi bi-x-lg"></i> Remove</button>'
                + '</div>'
                + '<div class="row g-2">'
                + '<div class="col-12 col-sm-5"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Donor Name <span class="text-danger">*</span></label>'
                + '<input type="text" name="donor_name_override[' + u.id + ']" class="form-control form-control-sm iw-ov-name" value="' + escHtml(dName) + '" placeholder="Enter donor name" required></div>'
                + '<div class="col-4 col-sm-2"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Age (Y)</label>'
                + '<input type="number" name="donor_age_override[' + u.id + ']" class="form-control form-control-sm iw-ov-age" value="' + escHtml(dAge) + '" min="16" max="80" placeholder="28"></div>'
                + '<div class="col-4 col-sm-2"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Sex</label>'
                + '<select name="donor_sex_override[' + u.id + ']" class="form-select form-select-sm iw-ov-sex" data-no-search="1">'
                + '<option value="Male"' + (dSex === 'Male' ? ' selected' : '') + '>Male</option>'
                + '<option value="Female"' + (dSex === 'Female' ? ' selected' : '') + '>Female</option>'
                + '<option value="Other"' + (dSex === 'Other' ? ' selected' : '') + '>Other</option>'
                + '</select></div>'
                + '<div class="col-4 col-sm-3"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Blood Group <span class="text-danger">*</span></label>'
                + '<select name="donor_bg_override[' + u.id + ']" class="form-select form-select-sm iw-ov-bg" data-no-search="1" required>' + bgOpts + '</select></div>'
                + '<div class="col-12 col-sm-4"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Type / Component <span class="text-danger">*</span></label>'
                + '<select name="component_override[' + u.id + ']" class="form-select form-select-sm iw-ov-comp" data-no-search="1" required>' + compOpts + '</select></div>'
                + '<div class="col-6 col-sm-2"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Issue Qty (mL)</label>'
                + '<input type="number" name="volume_ml_override[' + u.id + ']" class="form-control form-control-sm iw-ov-vol" value="' + escHtml(dVol) + '" min="0" max="1000" placeholder="Blank = 1 Pint"></div>'
                + '<div class="col-6 col-sm-3"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Stock Bag # (Fixed)</label>'
                + '<input type="text" class="form-control form-control-sm bg-light fw-semibold text-muted" value="' + escHtml(u.bag_no) + '" readonly tabindex="-1"></div>'
                + '<div class="col-12 col-sm-3"><label class="form-label mb-0 text-muted" style="font-size:0.72rem;">Issued / Report Bag # <span class="text-danger">*</span></label>'
                + '<input type="text" name="bag_no_override[' + u.id + ']" class="form-control form-control-sm iw-ov-bag" value="' + escHtml(dBag) + '" placeholder="Enter bag #" required></div>'
                + '</div>';
            card.querySelector('.iw-rm-unit').addEventListener('click', () => {
                state.selectedUnits.delete(u.id);
                renderBagList();
                recalcBilling();
            });
            card.querySelector('.iw-ov-bg').addEventListener('change', checkCompat);
            box.appendChild(card);
        });
        $('iwSelCount').textContent = String(count);
        const payMethod = ($('iwPayMethod') ? $('iwPayMethod').value : 'Cash').toLowerCase();
        if (payMethod.includes('due')) {
            $('iwPaid').value = '0';
        }
        updateDue();
        checkCompat();
    }

    if ($('iwBtnCopyDonorAll')) {
        $('iwBtnCopyDonorAll').addEventListener('click', () => {
            const cards = $('iwDonorRowsBox').querySelectorAll('[data-iw-unit-card]');
            if (cards.length < 2) return;
            const first = cards[0];
            const dName = (first.querySelector('.iw-ov-name') || {}).value || '';
            const dAge = (first.querySelector('.iw-ov-age') || {}).value || '';
            const dSex = (first.querySelector('.iw-ov-sex') || {}).value || 'Male';
            for (let i = 1; i < cards.length; i++) {
                const nIn = cards[i].querySelector('.iw-ov-name');
                const aIn = cards[i].querySelector('.iw-ov-age');
                const sIn = cards[i].querySelector('.iw-ov-sex');
                if (nIn && !nIn.value.trim()) nIn.value = dName;
                if (aIn && !aIn.value.trim()) aIn.value = dAge;
                if (sIn) sIn.value = dSex;
            }
        });
    }
    if ($('iwToggleConsBtn') && $('iwConsBox')) {
        $('iwToggleConsBtn').addEventListener('click', () => $('iwConsBox').classList.toggle('d-none'));
        document.querySelectorAll('.iw-cons-in').forEach((inp) => {
            inp.addEventListener('input', () => {
                let sum = 0;
                document.querySelectorAll('.iw-cons-in').forEach((x) => { sum += Math.max(0, parseInt(x.value || '0', 10) || 0); });
                $('iwConsBadge').textContent = String(sum);
                $('iwConsBadge').classList.toggle('d-none', sum <= 0);
            });
        });
    }
    if ($('iwPtBg')) {
        $('iwPtBg').addEventListener('change', checkCompat);
    }

    if ($('iwPtHospital') && $('iwCustomHospWrap')) {
        const chWrap = $('iwCustomHospWrap');
        const chErr = $('iwCustomHospErr');
        const showCh = (open) => {
            chWrap.classList.toggle('d-none', !open);
            if (chErr) { chErr.classList.add('d-none'); chErr.textContent = ''; }
            if (open && $('iwCustomHospName')) $('iwCustomHospName').focus();
        };
        $('iwPtHospital').addEventListener('change', () => {
            if ($('iwPtHospital').value === '__custom__') {
                showCh(true);
            } else {
                if ($('iwCustomHospName')) $('iwCustomHospName').value = '';
                showCh(false);
            }
        });
        if ($('iwToggleAddHospBtn')) {
            $('iwToggleAddHospBtn').addEventListener('click', () => showCh(chWrap.classList.contains('d-none')));
        }
        if ($('iwCancelCustomHospBtn')) {
            $('iwCancelCustomHospBtn').addEventListener('click', () => {
                if ($('iwCustomHospName')) $('iwCustomHospName').value = '';
                if ($('iwPtHospital').value === '__custom__') {
                    $('iwPtHospital').value = '0';
                    $('iwPtHospital').dispatchEvent(new Event('bbms:sync'));
                }
                showCh(false);
            });
        }
        if ($('iwSaveCustomHospBtn')) {
            $('iwSaveCustomHospBtn').addEventListener('click', async () => {
                const name = ($('iwCustomHospName').value || '').trim();
                if (!name) {
                    if (chErr) { chErr.textContent = 'Hospital Name likhein.'; chErr.classList.remove('d-none'); }
                    $('iwCustomHospName').focus();
                    return;
                }
                const btn = $('iwSaveCustomHospBtn');
                btn.disabled = true;
                if (chErr) chErr.classList.add('d-none');
                try {
                    const fd = new FormData();
                    fd.append('csrf_token', CSRF_TOKEN);
                    fd.append('action', 'quick_add_hospital');
                    fd.append('hospital_name', name);
                    const resp = await fetch(window.location.pathname, { method: 'POST', body: fd });
                    const data = await resp.json();
                    if (!resp.ok || !data.ok) {
                        throw new Error(data.error || 'Could not add hospital.');
                    }
                    const newId = Number(data.id);
                    if (!HOSPITALS.find((h) => h.id === newId)) {
                        const hpObj = { id: newId, code: data.hospital_code || '', name: data.hospital_name || name, phone: data.phone || '', due: 0 };
                        HOSPITALS.push(hpObj);
                        const o1 = document.createElement('option');
                        o1.value = String(newId);
                        o1.textContent = hpObj.name + (hpObj.code ? ' [' + hpObj.code + ']' : '');
                        $('iwPartySelect').appendChild(o1);
                        const o2 = document.createElement('option');
                        o2.value = String(newId);
                        o2.textContent = hpObj.name;
                        $('iwPtHospital').appendChild(o2);
                    }
                    $('iwCustomHospName').value = '';
                    $('iwPtHospital').value = String(newId);
                    $('iwPtHospital').dispatchEvent(new Event('change', { bubbles: true }));
                    $('iwPtHospital').dispatchEvent(new Event('bbms:sync'));
                    showCh(false);
                } catch (ex) {
                    if (chErr) { chErr.textContent = ex.message || 'Error saving hospital.'; chErr.classList.remove('d-none'); }
                } finally {
                    btn.disabled = false;
                }
            });
        }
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
        state.totalEdited = true;
        const pm = ($('iwPayMethod') ? $('iwPayMethod').value : 'Cash').toLowerCase();
        if (pm.includes('due')) {
            $('iwPaid').value = '0';
        } else if (!state.paidEdited) {
            const rawT = $('iwBillTotal').value;
            if (rawT === '') {
                $('iwPaid').value = '';
            } else {
                const total = parseFloat(rawT || '0') || 0;
                const disc = parseFloat($('iwDiscount').value || '0') || 0;
                $('iwPaid').value = String(Math.max(0, total - disc));
            }
        }
        updateDue();
    });
    if ($('iwPayMethod')) {
        $('iwPayMethod').addEventListener('change', () => {
            const pm = ($('iwPayMethod').value || '').toLowerCase();
            if (pm.includes('due')) {
                state.paidEdited = false;
                $('iwPaid').value = '0';
            } else if (!state.paidEdited) {
                const rawT = $('iwBillTotal').value;
                if (rawT !== '') {
                    const total = parseFloat(rawT || '0') || 0;
                    const disc = parseFloat($('iwDiscount').value || '0') || 0;
                    $('iwPaid').value = String(Math.max(0, total - disc));
                }
            }
            updateDue();
        });
    }
    $('iwDiscount').addEventListener('input', () => {
        const pm = ($('iwPayMethod') ? $('iwPayMethod').value : 'Cash').toLowerCase();
        if (!pm.includes('due') && !state.paidEdited) {
            const total = parseFloat($('iwBillTotal').value || '0') || 0;
            const disc = parseFloat($('iwDiscount').value || '0') || 0;
            $('iwPaid').value = Math.max(0, total - disc).toFixed(2);
        }
        updateDue();
    });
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
            return;
        }
        if (!checkCompat()) {
            e.preventDefault();
            alert($('iwCompatWarn').textContent || 'Incompatible Blood Group selected!');
        }
    });
})();
</script>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
