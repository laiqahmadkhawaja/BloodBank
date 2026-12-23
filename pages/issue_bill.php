<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_any_perm(['issues.view', 'reports.view', 'finance.view']);

bbms_simple_defaults_ensure();
$issueId = (int)($_GET['id'] ?? 0);
$invoiceIdParam = (int)($_GET['invoice_id'] ?? 0);

$issue = null;
$invoice = null;
if ($issueId > 0) {
    $issue = db_fetch_one(
        "SELECT bi.*, p.patient_code, p.full_name AS patient_name, p.gender, p.age_years, p.blood_group AS patient_bg, p.contact_phone,
                h.hospital_name, u.full_name AS issued_by_name, br.request_code, br.special_requirements
         FROM blood_issues bi
         INNER JOIN patients p ON p.id = bi.patient_id
         INNER JOIN hospitals h ON h.id = bi.hospital_id
         INNER JOIN blood_requests br ON br.id = bi.request_id
         LEFT JOIN users u ON u.id = bi.issued_by
         WHERE bi.id = ?",
        [$issueId],
        'i'
    );
    if ($issue) {
        $invoice = db_fetch_one("SELECT * FROM invoices WHERE issue_id = ? AND is_deleted = 0 ORDER BY id DESC LIMIT 1", [$issueId], 'i');
    }
} elseif ($invoiceIdParam > 0) {
    $invoice = db_fetch_one("SELECT * FROM invoices WHERE id = ? AND is_deleted = 0", [$invoiceIdParam], 'i');
    if ($invoice) {
        if (!empty($invoice['issue_id'])) {
            $issueId = (int)$invoice['issue_id'];
            $issue = db_fetch_one(
                "SELECT bi.*, p.patient_code, p.full_name AS patient_name, p.gender, p.age_years, p.blood_group AS patient_bg, p.contact_phone,
                        h.hospital_name, u.full_name AS issued_by_name, br.request_code, br.special_requirements
                 FROM blood_issues bi
                 INNER JOIN patients p ON p.id = bi.patient_id
                 INNER JOIN hospitals h ON h.id = bi.hospital_id
                 INNER JOIN blood_requests br ON br.id = bi.request_id
                 LEFT JOIN users u ON u.id = bi.issued_by
                 WHERE bi.id = ?",
                [$issueId],
                'i'
            );
        }
        if (!$issue) {
            $pat = !empty($invoice['patient_id'])
                ? db_fetch_one("SELECT * FROM patients WHERE id = ?", [(int)$invoice['patient_id']], 'i')
                : null;
            $hosp = db_fetch_one("SELECT * FROM hospitals WHERE id = ?", [(int)$invoice['hospital_id']], 'i');
            $uCreated = !empty($invoice['created_by'])
                ? db_fetch_val("SELECT full_name FROM users WHERE id = ?", [(int)$invoice['created_by']], 'i')
                : 'Staff';
            $issue = [
                'id' => 0,
                'issue_code' => $invoice['invoice_number'],
                'voucher_number' => $invoice['invoice_number'],
                'issue_datetime' => $invoice['invoice_date'] . ' 00:00:00',
                'patient_code' => $pat['patient_code'] ?? ($hosp['hospital_code'] ?? '—'),
                'patient_name' => $pat['full_name'] ?? ($hosp['hospital_name'] ?? 'Party'),
                'gender' => $pat['gender'] ?? '',
                'age_years' => $pat['age_years'] ?? 0,
                'patient_bg' => $pat['blood_group'] ?? '',
                'contact_phone' => $pat['contact_phone'] ?? ($hosp['contact_phone'] ?? ''),
                'hospital_name' => $hosp['hospital_name'] ?? 'Counter',
                'issued_by_name' => $uCreated ?: 'Staff',
                'received_by' => $pat['full_name'] ?? ($hosp['hospital_name'] ?? 'Party'),
                'receiver_id_no' => '',
                'special_requirements' => 'Manual / Khata Bill',
                'notes' => $invoice['notes'] ?? '',
            ];
        }
    }
}

if (!$issue && !$invoice) {
    set_flash('warning', 'Issue / Bill record not found.');
    redirect('pages/quick_issue.php');
}

$items = $issueId > 0 ? db_fetch_all(
    "SELECT bii.*, bc.name AS comp_name, bc.short_code AS comp_code, bc.default_price, bu.volume_ml
     FROM blood_issue_items bii
     INNER JOIN blood_components bc ON bc.id = bii.component_id
     INNER JOIN blood_units bu ON bu.id = bii.blood_unit_id
     WHERE bii.issue_id = ?
     ORDER BY bii.id ASC",
    [$issueId],
    'i'
) : [];
foreach ($items as &$it) {
    $it['_method'] = bbms_unit_screening_method((int)$it['blood_unit_id']);
}
unset($it);

$invItems = $invoice ? db_fetch_all("SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id ASC", [(int)$invoice['id']], 'i') : [];
$invItemByUnit = [];
foreach ($invItems as $ii) {
    if (!empty($ii['blood_unit_id'])) {
        $invItemByUnit[(int)$ii['blood_unit_id']] = (float)$ii['line_total'];
    }
}
$payments = $invoice ? db_fetch_all("SELECT * FROM payments WHERE invoice_id = ? AND status != 'Voided' ORDER BY id ASC", [(int)$invoice['id']], 'i') : [];

$centerTitle = bbms_center_title();
$centerSub = (string)setting('report_center_subtitle', '24/7 Blood Bank Service Provider');
$footerAddr = bbms_center_address_line();
$cur = (string)setting('currency_symbol', 'PKR');

$payStatus = $invoice ? $invoice['status'] : 'Paid';
$statusClass = match ($payStatus) {
    'Paid' => 'border-success text-success',
    'Partially Paid' => 'border-warning text-warning',
    default => 'border-danger text-danger',
};
$statusLabel = match ($payStatus) {
    'Paid' => 'PAID',
    'Partially Paid' => 'PARTIALLY PAID (DUE)',
    default => 'DUE / UNPAID',
};

$page_title = 'Blood Issue Bill — ' . ($invoice['invoice_number'] ?? $issue['voucher_number']);
$page_subtitle = 'Printable Blood Issue Bill & Payment Summary';
$breadcrumbs = [['label' => 'Issue / Sell Blood', 'url' => 'pages/quick_issue.php'], ['label' => 'Bill ' . ($invoice['invoice_number'] ?? $issue['voucher_number'])]];
include __DIR__ . '/../includes/layout_start.php';
?>

<style>
@page { size: A4 portrait; margin: 10mm; }
@media print {
    .bbms-sidebar, .bbms-topbar, .no-print, .bbms-breadcrumb, .bbms-toast-container { display: none !important; }
    .bbms-main, .bbms-content { margin: 0 !important; padding: 0 !important; }
    body { background: #fff !important; }
    .bill-sheet { box-shadow: none !important; border: 1.5px solid #222 !important; max-width: 100% !important; }
}
.bill-sheet {
    background: #fff;
    border: 1.5px solid #2c3e50;
    border-radius: 6px;
    padding: 20px 24px;
    max-width: 760px;
    margin: 0 auto;
    color: #111;
}
.pay-stamp {
    display: inline-block;
    border: 2px solid;
    border-radius: 6px;
    padding: 3px 12px;
    font-weight: 800;
    font-size: 0.9rem;
    letter-spacing: 0.6px;
}
.doc-no-hf .doc-hf-head,
.doc-no-hf .doc-hf-foot {
    display: none !important;
}
</style>

<?php
$billNo = (string)($invoice['invoice_number'] ?? $issue['voucher_number']);
$billFileSafe = preg_replace('/[^A-Za-z0-9_-]+/', '_', $billNo);
$waPhoneDigits = preg_replace('/\D/', '', (string)($issue['receiver_id_no'] ?: $issue['contact_phone']));
if (str_starts_with($waPhoneDigits, '0')) {
    $waPhoneDigits = '92' . substr($waPhoneDigits, 1);
}
$waLines = [
    '*' . $centerTitle . '*',
    'BLOOD ISSUE BILL (' . $billNo . ')',
    'Issue #: ' . $issue['issue_code'] . ' | Date: ' . format_datetime($issue['issue_datetime']),
    'Hospital: ' . $issue['hospital_name'],
    'Buyer / Patient: ' . $issue['patient_name'],
    'Cross Match: ' . ($issue['special_requirements'] ?: 'Cross Match Compatible'),
    '--- Bags (' . count($items) . ') ---',
];
foreach ($items as $idx => $it) {
    $bDisp = bbms_display_bag_no($it['unit_barcode']) ?: '—';
    $waLines[] = ($idx + 1) . '. Bag: ' . $bDisp . ' | ' . format_blood_group($it['blood_group']) . ' (' . $it['comp_code'] . ') - ' . $cur . ' ' . number_format($invItemByUnit[(int)$it['blood_unit_id']] ?? (float)$it['default_price'], 0);
}
$waLines[] = 'Total: ' . format_money($invoice['total_amount'] ?? 0) . ' | Paid: ' . format_money($invoice['paid_amount'] ?? 0) . ' | Due: ' . format_money($invoice['balance_amount'] ?? 0) . ' (' . $statusLabel . ')';
$waBillMsg = implode("\n", $waLines);
$waBillHref = ($waPhoneDigits !== '' && strlen($waPhoneDigits) >= 10)
    ? ('https://wa.me/' . $waPhoneDigits . '?text=' . rawurlencode($waBillMsg))
    : ('https://wa.me/?text=' . rawurlencode($waBillMsg));
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 no-print mx-auto" style="max-width:760px;">
    <a href="<?= e(url('pages/quick_issue.php')) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to Issue / Sale</a>
    <div class="d-flex gap-2 flex-wrap">
        <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold" id="btnToggleHF" title="Hide Header & Footer for letterhead / plain print">
            <i class="bi bi-layout-text-window-reverse me-1"></i>Without Header / Footer
        </button>
        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" id="btnDownloadBill"
                data-doc-download="1"
                data-doc-selector=".bill-sheet"
                data-doc-filename="<?= e('Bill_' . $billFileSafe . '.pdf') ?>"
                data-doc-title="<?= e('Blood Issue Bill - ' . $billNo) ?>">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </button>
        <a href="<?= e($waBillHref) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success fw-semibold" id="btnWaBill"
                data-doc-whatsapp="1"
                data-wa-url="<?= e($waBillHref) ?>"
                data-doc-selector=".bill-sheet"
                data-doc-filename="<?= e('Bill_' . $billFileSafe . '.pdf') ?>"
                data-share-title="<?= e('Blood Issue Bill - ' . $billNo) ?>"
                data-share-text="<?= e($waBillMsg) ?>">
            <i class="bi bi-whatsapp me-1"></i>WhatsApp PDF
        </a>
        <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold" id="btnShareBill"
                data-doc-share="1"
                data-doc-selector=".bill-sheet"
                data-doc-filename="<?= e('Bill_' . $billFileSafe . '.pdf') ?>"
                data-share-title="<?= e('Blood Issue Bill - ' . $billNo) ?>"
                data-share-text="<?= e($waBillMsg) ?>">
            <i class="bi bi-share me-1"></i>Share PDF
        </button>
        <?php if ($issueId > 0): ?>
        <a href="<?= e(url('pages/issue_report.php?id=' . $issueId)) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-file-earmark-medical me-1"></i>Cross Match Report + Consent</a>
        <?php endif; ?>
        <button type="button" onclick="window.print()" class="btn btn-blood"><i class="bi bi-printer me-1"></i>Print Bill</button>
    </div>
</div>

<div class="bbms-doc-stage" data-doc-width="760">
<div class="bbms-doc-scale">
<div class="bill-sheet" id="issueBillSheet">
    <div class="doc-hf-head d-flex justify-content-between align-items-start border-bottom border-dark pb-2 mb-3">
        <div class="d-flex align-items-center gap-2">
            <?php $billLogoUrl = bbms_logo_url(); ?>
            <?php if ($billLogoUrl !== ''): ?>
            <img src="<?= e($billLogoUrl) ?>" alt="Logo" style="max-height:54px;max-width:80px;object-fit:contain;">
            <?php endif; ?>
            <div>
                <h4 class="fw-bold text-uppercase mb-0"><?= e($centerTitle) ?></h4>
                <div class="small text-muted"><?= e($centerSub) ?></div>
                <?php if ($footerAddr !== ''): ?>
                <div class="small text-muted" style="font-size:0.78rem;"><?= e($footerAddr) ?></div>
                <?php endif; ?>
            </div>
        </div>
        <div class="text-end">
            <div class="fw-bold text-uppercase text-danger" style="font-size:1.05rem;">BLOOD ISSUE BILL</div>
            <div class="small"><strong>Bill #:</strong> <?= e($invoice['invoice_number'] ?? $issue['voucher_number']) ?></div>
            <div class="small"><strong>Issue #:</strong> <?= e($issue['issue_code']) ?></div>
            <div class="small"><strong>Date:</strong> <?= e(format_datetime($issue['issue_datetime'])) ?></div>
        </div>
    </div>

    <div class="row g-2 bg-light border rounded p-3 mb-3" style="font-size:0.96rem;">
        <div class="col-md-6"><strong>Buyer / Patient:</strong> <span class="fw-bold text-dark"><?= e($issue['patient_name']) ?></span></div>
        <div class="col-md-6"><strong>Hospital / Counter:</strong> <span class="fw-bold text-dark"><?= e($issue['hospital_name']) ?></span></div>
        <div class="col-md-4"><strong>Phone:</strong> <span class="fw-semibold text-dark"><?= e($issue['contact_phone'] ?: '—') ?></span></div>
        <div class="col-md-4"><strong>Received By:</strong> <span class="fw-semibold text-dark"><?= e($issue['received_by']) ?><?= !empty($issue['receiver_id_no']) ? ' (' . e($issue['receiver_id_no']) . ')' : '' ?></span></div>
        <div class="col-md-4"><strong>Cross Match:</strong> <span class="fw-semibold text-dark"><?= e($issue['special_requirements'] ?: 'Cross Match Compatible') ?></span></div>
    </div>

    <table class="table table-bordered table-sm align-middle small mb-3">
        <thead class="table-light">
            <tr>
                <th>#</th>
                <th>Blood Group</th>
                <th>Component</th>
                <th>Bag #</th>
                <th>Screening</th>
                <th class="text-end">Amount (<?= e($cur) ?>)</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($items)): ?>
            <?php foreach ($items as $idx => $it):
                $lineAmt = $invItemByUnit[(int)$it['blood_unit_id']] ?? ((float)$it['default_price']);
            ?>
            <tr>
                <td><?= $idx + 1 ?></td>
                <td class="fw-bold text-danger"><?= e(format_blood_group($it['blood_group'])) ?></td>
                <td><?= e($it['comp_name']) ?> (<?= e($it['comp_code']) ?>)</td>
                <td class="fw-bold"><?= e(bbms_display_bag_no($it['unit_barcode']) ?: '—') ?></td>
                <td><?= e($it['_method']) ?></td>
                <td class="text-end fw-semibold"><?= number_format($lineAmt, 2) ?></td>
            </tr>
            <?php endforeach; ?>
            <?php elseif (!empty($invItems)): ?>
            <?php foreach ($invItems as $idx => $ii): ?>
            <tr>
                <td><?= $idx + 1 ?></td>
                <td>—</td>
                <td colspan="3"><?= e($ii['description'] ?? 'Khata / Bill Item') ?></td>
                <td class="text-end fw-semibold"><?= number_format((float)($ii['line_total'] ?? 0), 2) ?></td>
            </tr>
            <?php endforeach; ?>
            <?php else: ?>
            <tr>
                <td>1</td>
                <td>—</td>
                <td colspan="3"><?= e(($issue['notes'] ?? '') !== '' ? $issue['notes'] : 'Khata Receivable Entry') ?></td>
                <td class="text-end fw-semibold"><?= number_format((float)($invoice['total_amount'] ?? 0), 2) ?></td>
            </tr>
            <?php endif; ?>
        </tbody>
    </table>

    <div class="row align-items-end g-3">
        <div class="col-md-7">
            <?php
            $stampAmt = ((float)($invoice['balance_amount'] ?? 0) > 0.009)
                ? (float)($invoice['balance_amount'] ?? 0)
                : (float)($invoice['paid_amount'] ?? 0);
            ?>
            <div class="pay-stamp <?= $statusClass ?> mb-2 px-3 py-2" style="font-size:1.15rem;letter-spacing:0.5px;">
                <?= e($statusLabel) ?> &mdash; <?= format_money($stampAmt) ?>
            </div>
            <?php if (!empty($payments)): ?>
            <div class="small text-muted">
                <strong>Payments:</strong>
                <?php foreach ($payments as $p): ?>
                    <div><?= e($p['receipt_number']) ?> &mdash; <?= e($p['payment_method']) ?>: <?= format_money($p['amount']) ?> (<?= e(format_date($p['payment_date'])) ?>)</div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($issue['notes'])): ?>
            <div class="small text-muted mt-1"><strong>Note:</strong> <?= e($issue['notes']) ?></div>
            <?php endif; ?>
        </div>
        <div class="col-md-5">
            <table class="table table-sm table-borderless small mb-0">
                <tr><td class="text-muted">Total Bags:</td><td class="text-end fw-bold"><?= count($items) ?></td></tr>
                <tr><td class="text-muted">Subtotal:</td><td class="text-end"><?= format_money($invoice['subtotal'] ?? 0) ?></td></tr>
                <?php if ((float)($invoice['discount_amount'] ?? 0) > 0): ?>
                <tr><td class="text-muted">Discount:</td><td class="text-end">- <?= format_money($invoice['discount_amount']) ?></td></tr>
                <?php endif; ?>
                <tr class="border-top"><td class="fw-bold">Net Total:</td><td class="text-end fw-bold fs-5"><?= format_money($invoice['total_amount'] ?? 0) ?></td></tr>
                <tr><td class="text-success fw-bold">Paid Amount:</td><td class="text-end text-success fw-bold fs-5"><?= format_money($invoice['paid_amount'] ?? 0) ?></td></tr>
                <tr><td class="text-danger fw-bold">Due / Balance:</td><td class="text-end text-danger fw-bold fs-5"><?= format_money($invoice['balance_amount'] ?? 0) ?></td></tr>
            </table>
        </div>
    </div>

    <div class="doc-hf-foot row mt-4 pt-2 small">
        <div class="col-6">
            <div class="border-top pt-1 text-center" style="max-width:220px;">Receiver Signature</div>
        </div>
        <div class="col-6 text-end">
            <div class="border-top pt-1 text-center ms-auto" style="max-width:220px;">Issued By: <?= e($issue['issued_by_name'] ?? 'Staff') ?></div>
        </div>
    </div>
</div>
</div>
</div>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    var btn = document.getElementById("btnToggleHF");
    var sheet = document.getElementById("issueBillSheet");
    if (btn && sheet) {
        btn.addEventListener("click", function(){
            var hidden = sheet.classList.toggle("doc-no-hf");
            btn.classList.toggle("btn-dark", hidden);
            btn.classList.toggle("btn-outline-secondary", !hidden);
            btn.innerHTML = hidden
                ? "<i class=\"bi bi-eye me-1\"></i>Show Header / Footer"
                : "<i class=\"bi bi-layout-text-window-reverse me-1\"></i>Without Header / Footer";
        });
    }
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
