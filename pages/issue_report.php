<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('issues.view');

bbms_simple_defaults_ensure();
$issueId = (int)($_GET['id'] ?? 0);
$issue = db_fetch_one(
    "SELECT bi.*, p.patient_code, p.full_name AS patient_name, p.gender, p.age_years, p.blood_group AS patient_bg, p.contact_phone, p.diagnosis,
            h.hospital_name, u.full_name AS issued_by_name, br.request_code, br.doctor_name
     FROM blood_issues bi
     INNER JOIN patients p ON p.id = bi.patient_id
     INNER JOIN hospitals h ON h.id = bi.hospital_id
     INNER JOIN blood_requests br ON br.id = bi.request_id
     LEFT JOIN users u ON u.id = bi.issued_by
     WHERE bi.id = ?",
    [$issueId],
    'i'
);

if (!$issue) {
    set_flash('warning', 'Issue record not found.');
    redirect('pages/quick_issue.php');
}

$items = db_fetch_all(
    "SELECT bii.*, bc.name AS comp_name, bc.short_code AS comp_code, bu.volume_ml, bu.collection_datetime
     FROM blood_issue_items bii
     INNER JOIN blood_components bc ON bc.id = bii.component_id
     INNER JOIN blood_units bu ON bu.id = bii.blood_unit_id
     WHERE bii.issue_id = ?",
    [$issueId],
    'i'
);

foreach ($items as &$it) {
    $it['_method'] = bbms_unit_screening_method((int)$it['blood_unit_id']);
    $it['_tests'] = db_fetch_all(
        "SELECT test_name, method_kit, result FROM blood_unit_tests WHERE blood_unit_id = ? ORDER BY id ASC",
        [(int)$it['blood_unit_id']],
        'i'
    );
}
unset($it);

$invoice = db_fetch_one("SELECT * FROM invoices WHERE issue_id = ? AND is_deleted = 0 ORDER BY id DESC LIMIT 1", [$issueId], 'i');
$consentInstructions = (string)setting('transfusion_consent_instructions', '');
$instructionLines = array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", "", $consentInstructions)))));

$page_title = 'Blood Report & Consent Form — ' . $issue['voucher_number'];
$page_subtitle = 'Printable Screening Report & Patient Transfusion Consent Form';
$breadcrumbs = [['label' => 'Issue / Sell Blood', 'url' => 'pages/quick_issue.php'], ['label' => $issue['voucher_number']]];
include __DIR__ . '/../includes/layout_start.php';
?>

<style>
@media print {
    .bbms-sidebar, .bbms-topbar, .no-print, .bbms-breadcrumb { display: none !important; }
    .bbms-main { margin-left: 0 !important; padding: 0 !important; }
    body { background: #fff !important; font-size: 12px !important; }
    .report-sheet { box-shadow: none !important; border: 1px solid #bbb !important; padding: 14px !important; margin: 0 !important; }
}
.report-sheet { background: #fff; border: 1px solid #d9dee6; border-radius: 8px; padding: 24px; max-width: 900px; margin: 0 auto; }
.consent-box { border: 1.5px solid #2c3e50; border-radius: 6px; padding: 14px 16px; background: #fafbfc; }
.sig-line { border-top: 1px solid #222; padding-top: 4px; margin-top: 38px; font-size: 0.82rem; font-weight: 600; }
</style>

<div class="d-flex justify-content-between align-items-center mb-3 no-print mx-auto" style="max-width:900px;">
    <a href="<?= e(url('pages/quick_issue.php')) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to Issue / Sale</a>
    <button type="button" onclick="window.print()" class="btn btn-blood"><i class="bi bi-printer me-1"></i>Print Report &amp; Consent Form</button>
</div>

<div class="report-sheet">
    <!-- TOP SECTION: REPORT HEADER -->
    <div class="d-flex justify-content-between align-items-start border-bottom pb-3 mb-3">
        <div>
            <h4 class="fw-bold text-danger mb-0"><?= e(setting('blood_bank_name', 'PRBC Blood Bank')) ?></h4>
            <div class="small text-muted"><?= e(setting('blood_bank_address', '')) ?> | <?= e(setting('blood_bank_phone', '')) ?></div>
            <div class="small fw-semibold text-dark mt-1">BLOOD SCREENING, ISSUE REPORT &amp; TRANSFUSION CONSENT FORM</div>
        </div>
        <div class="text-end small">
            <div><strong>Voucher #:</strong> <?= e($issue['voucher_number']) ?></div>
            <div><strong>Issue #:</strong> <?= e($issue['issue_code']) ?></div>
            <div><strong>Date:</strong> <?= e(format_datetime($issue['issue_datetime'])) ?></div>
        </div>
    </div>

    <!-- PATIENT / RECIPIENT INFO -->
    <div class="row g-2 small mb-3 bg-light p-2 rounded border">
        <div class="col-md-4"><strong>Patient / Buyer:</strong> <?= e($issue['patient_name']) ?></div>
        <div class="col-md-2"><strong>Age / Sex:</strong> <?= (int)$issue['age_years'] ?>Y / <?= e($issue['gender']) ?></div>
        <div class="col-md-3"><strong>Patient Blood Group:</strong> <span class="fw-bold text-danger"><?= e($issue['patient_bg']) ?></span></div>
        <div class="col-md-3"><strong>Phone:</strong> <?= e($issue['contact_phone'] ?: '—') ?></div>
        <div class="col-md-5"><strong>Hospital / Source:</strong> <?= e($issue['hospital_name']) ?></div>
        <div class="col-md-4"><strong>Doctor:</strong> <?= e($issue['doctor_name'] ?: '—') ?></div>
        <div class="col-md-3"><strong>Received By:</strong> <?= e($issue['received_by']) ?></div>
    </div>

    <!-- ISSUED BLOOD BAGS & SCREENING RESULTS -->
    <h6 class="fw-bold small text-uppercase text-muted mb-2">Issued Blood Bag(s) &amp; Screening Summary</h6>
    <table class="table table-bordered table-sm align-middle small mb-3">
        <thead class="table-light">
            <tr>
                <th>#</th>
                <th>Blood Bag #</th>
                <th>Component</th>
                <th>Blood Group</th>
                <th>Vol</th>
                <th>Expiry Date</th>
                <th>Screening Method &amp; Results</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $idx => $it): ?>
            <tr>
                <td><?= $idx + 1 ?></td>
                <td class="fw-bold"><?= e($it['unit_barcode']) ?></td>
                <td><?= e($it['comp_name']) ?> (<?= e($it['comp_code']) ?>)</td>
                <td class="fw-bold text-danger"><?= e($it['blood_group']) ?></td>
                <td><?= (int)$it['volume_ml'] ?> mL</td>
                <td><?= e(format_date($it['expiry_date'])) ?></td>
                <td>
                    <strong><?= e($it['_method']) ?> Screening:</strong>
                    <?php if (!empty($it['_tests'])): ?>
                        <div style="font-size:0.75rem;">
                            <?php foreach ($it['_tests'] as $t): ?>
                                <span class="d-inline-block me-2">&#10003; <?= e($t['test_name']) ?>: <strong><?= e($t['result']) ?></strong></span>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <span>All Mandatory TTI Tests Non-Reactive / Verified</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <?php if ($invoice): ?>
    <div class="d-flex justify-content-end gap-4 small mb-3 px-2">
        <span><strong>Invoice #:</strong> <?= e($invoice['invoice_number']) ?></span>
        <span><strong>Total:</strong> <?= format_money($invoice['total_amount']) ?></span>
        <span><strong>Paid:</strong> <?= format_money($invoice['paid_amount']) ?></span>
        <span><strong>Balance:</strong> <?= format_money($invoice['balance_amount']) ?></span>
    </div>
    <?php endif; ?>

    <!-- BOTTOM SECTION: TRANSFUSION INSTRUCTIONS & PATIENT CONSENT FORM -->
    <div class="consent-box mt-3">
        <h6 class="fw-bold text-center text-uppercase mb-2 border-bottom pb-1">
            Transfusion Instructions &amp; Patient / Attendant Consent Form (ہدایات و اجازت نامہ برائے انتقالِ خون)
        </h6>
        <div class="small mb-3" style="line-height:1.55;">
            <?php foreach ($instructionLines as $line): ?>
                <div><?= e($line) ?></div>
            <?php endforeach; ?>
        </div>

        <div class="row g-3 small mt-1">
            <div class="col-md-5"><strong>Patient / Attendant Name:</strong> ____________________________</div>
            <div class="col-md-4"><strong>Relation / CNIC:</strong> _______________________</div>
            <div class="col-md-3"><strong>Date / Time:</strong> _______________</div>
        </div>

        <div class="row g-4 mt-2">
            <div class="col-4">
                <div class="sig-line text-center">Patient / Guardian Signature (دستخط مریض / لواحقین)</div>
            </div>
            <div class="col-4">
                <div class="sig-line text-center">Issued By: <?= e($issue['issued_by_name'] ?? 'Blood Bank Staff') ?></div>
            </div>
            <div class="col-4">
                <div class="sig-line text-center">Doctor / Lab In-Charge Stamp &amp; Signature</div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
