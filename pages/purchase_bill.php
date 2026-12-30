<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_any_perm(['reports.view', 'finance.view', 'inventory.view']);

bbms_simple_defaults_ensure();
$expenseId = (int)($_GET['id'] ?? 0);
$exp = db_fetch_one(
    "SELECT e.*, u.full_name AS created_by_name, au.full_name AS approved_by_name
     FROM expenses e
     LEFT JOIN users u ON u.id = e.created_by
     LEFT JOIN users au ON au.id = e.approved_by
     WHERE e.id = ? AND e.is_deleted = 0",
    [$expenseId],
    'i'
);

if (!$exp) {
    set_flash('warning', 'Purchase / Expense bill record not found.');
    redirect('pages/party_ledger.php');
}

// Resolve associated purchased blood bags from description bag codes (or supplier purchase logs)
$desc = (string)($exp['description'] ?? '');
$vendorName = trim((string)($exp['vendor_name'] ?? ''));
$matchedUnits = [];
$bagTokens = [];
if (preg_match('/Purchased\s+\d+\s+blood bag\(s\):\s*(.+)$/i', $desc, $bm)) {
    $rawList = preg_replace('/\s*\[(Settled|Bulk Settled|Payment|Adjusted|Switched).*$/i', '', $bm[1]);
    foreach (explode(',', $rawList) as $part) {
        $tok = trim(preg_replace('/\s*\([^)]*\).*$/', '', trim($part)));
        if ($tok !== '') {
            $bagTokens[] = $tok;
        }
    }
}
$bagTokens = array_values(array_unique($bagTokens));
$matchConds = [];
$matchParams = [];
if (!empty($bagTokens)) {
    $ph = implode(',', array_fill(0, count($bagTokens), '?'));
    $matchConds[] = "(bu.barcode IN ({$ph}) OR bu.unit_code IN ({$ph}))";
    $matchParams = array_merge($matchParams, $bagTokens, $bagTokens);
}
if ($vendorName !== '' && ($exp['category'] ?? '') === 'Blood Bags Purchase' && !empty($exp['created_at'])) {
    $matchConds[] = "(d.donor_type = 'External Purchase' AND LOWER(TRIM(d.full_name)) = LOWER(?) AND ABS(TIMESTAMPDIFF(SECOND, bu.created_at, ?)) <= 15)";
    $matchParams[] = $vendorName;
    $matchParams[] = (string)$exp['created_at'];
}
if (!empty($matchConds)) {
    $matchedUnits = db_fetch_all(
        "SELECT bu.*, bc.short_code AS comp_code, bc.name AS comp_name, don.donation_date AS bleeding_date
         FROM blood_units bu
         LEFT JOIN donors d ON d.id = bu.donor_id
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         LEFT JOIN donations don ON don.id = bu.donation_id
         WHERE bu.is_deleted = 0 AND (" . implode(' OR ', $matchConds) . ")
         ORDER BY bu.id ASC",
        $matchParams
    );
}
if (empty($matchedUnits) && $vendorName !== '' && ($exp['category'] ?? '') === 'Blood Bags Purchase') {
    $matchedUnits = db_fetch_all(
        "SELECT bu.*, bc.short_code AS comp_code, bc.name AS comp_name, don.donation_date AS bleeding_date
         FROM blood_units bu
         INNER JOIN donors d ON d.id = bu.donor_id
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         LEFT JOIN donations don ON don.id = bu.donation_id
         WHERE bu.is_deleted = 0 AND d.donor_type = 'External Purchase'
           AND LOWER(TRIM(d.full_name)) = LOWER(?)
           AND DATE(bu.collection_datetime) = ?
         ORDER BY bu.id ASC",
        [$vendorName, $exp['expense_date']],
        'ss'
    );
}
foreach ($matchedUnits as &$mu) {
    $mu['_method'] = bbms_unit_screening_method((int)$mu['id']);
}
unset($mu);

$centerTitle = bbms_center_title();
$centerSub = (string)setting('report_center_subtitle', '24/7 Blood Bank Service Provider');
$footerAddr = bbms_center_address_line();
$cur = (string)setting('currency_symbol', 'PKR');

$isDue = stripos((string)($exp['payment_method'] ?? ''), 'Due') !== false;
$statusClass = $isDue ? 'border-danger text-danger' : 'border-success text-success';
$statusLabel = $isDue ? 'PAYABLE DUE (دینے ہیں)' : ('PAID (' . strtoupper((string)$exp['payment_method']) . ')');
$billCode = (string)($exp['expense_code'] ?: ('EXP-' . $expenseId));
$billFileSafe = preg_replace('/[^A-Za-z0-9_-]+/', '_', $billCode);

$backUrl = $vendorName !== ''
    ? ('pages/party_ledger.php?mode=party&party=' . urlencode($vendorName))
    : 'pages/party_ledger.php';

$waLines = [
    '*' . $centerTitle . '*',
    'SUPPLIER / PURCHASE BILL (' . $billCode . ')',
    'Date: ' . format_date($exp['expense_date']),
    'Party / Supplier: ' . ($vendorName !== '' ? $vendorName : '—'),
    'Category: ' . ($exp['category'] ?: 'Purchase / Khata'),
    'Details: ' . $desc,
    'Amount: ' . format_money($exp['amount']) . ' (' . ($isDue ? 'DUE' : 'PAID - ' . $exp['payment_method']) . ')',
];
$waMsg = implode("\n", $waLines);
$waHref = 'https://wa.me/?text=' . rawurlencode($waMsg);

$page_title = 'Purchase / Payable Bill — ' . $billCode;
$page_subtitle = 'Printable Supplier Purchase & Payable Khata Bill';
$breadcrumbs = [['label' => 'Party Khata', 'url' => $backUrl], ['label' => $billCode]];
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
    font-size: 0.88rem;
    letter-spacing: 0.5px;
}
.doc-no-hf .doc-hf-head,
.doc-no-hf .doc-hf-foot {
    display: none !important;
}
</style>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 no-print mx-auto" style="max-width:760px;">
    <a href="<?= e(url($backUrl)) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to Party Khata</a>
    <div class="d-flex gap-2 flex-wrap">
        <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold" id="btnToggleHF" title="Hide Header & Footer for letterhead / plain print">
            <i class="bi bi-layout-text-window-reverse me-1"></i>Without Header / Footer
        </button>
        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" id="btnDownloadPurchaseBill"
                data-doc-download="1"
                data-doc-selector=".bill-sheet"
                data-doc-filename="<?= e('Purchase_Bill_' . $billFileSafe . '.pdf') ?>"
                data-doc-title="<?= e('Purchase Bill - ' . $billCode) ?>">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </button>
        <a href="<?= e($waHref) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success fw-semibold" id="btnWaPurchaseBill"
                data-doc-whatsapp="1"
                data-wa-url="<?= e($waHref) ?>"
                data-doc-selector=".bill-sheet"
                data-doc-filename="<?= e('Purchase_Bill_' . $billFileSafe . '.pdf') ?>"
                data-share-title="<?= e('Purchase Bill - ' . $billCode) ?>"
                data-share-text="<?= e($waMsg) ?>">
            <i class="bi bi-whatsapp me-1"></i>WhatsApp PDF
        </a>
        <a href="<?= e(url('pages/shift_sheet.php?date=' . urlencode($exp['expense_date']))) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-calendar2-check me-1"></i>Shift Sheet</a>
        <button type="button" onclick="window.print()" class="btn btn-blood"><i class="bi bi-printer me-1"></i>Print Bill</button>
    </div>
</div>

<div class="bbms-doc-stage" data-doc-width="760">
<div class="bbms-doc-scale">
<div class="bill-sheet" id="purchaseBillSheet">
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
            <div class="fw-bold text-uppercase text-primary" style="font-size:1.05rem;">PURCHASE / PAYABLE BILL</div>
            <div class="small"><strong>Voucher #:</strong> <?= e($billCode) ?></div>
            <?php if (!empty($exp['reference_no'])): ?>
            <div class="small"><strong>Party Ref #:</strong> <?= e($exp['reference_no']) ?></div>
            <?php endif; ?>
            <div class="small"><strong>Date:</strong> <?= e(format_date($exp['expense_date'])) ?></div>
        </div>
    </div>

    <div class="row g-2 small bg-light border rounded p-2 mb-3">
        <div class="col-md-6"><strong>Supplier / Party:</strong> <?= e($vendorName !== '' ? $vendorName : '—') ?></div>
        <div class="col-md-6"><strong>Category:</strong> <?= e($exp['category'] ?: 'Blood Bags Purchase') ?></div>
        <div class="col-md-4"><strong>Voucher #:</strong> <?= e($billCode) ?></div>
        <div class="col-md-4"><strong>Date:</strong> <?= e(format_date($exp['expense_date'])) ?></div>
        <div class="col-md-4"><strong>Payment Method:</strong> <?= e($exp['payment_method']) ?></div>
    </div>

    <?php if (!empty($matchedUnits)): ?>
    <table class="table table-bordered table-sm align-middle small mb-3">
        <thead class="table-light">
            <tr>
                <th>#</th>
                <th>Bag #</th>
                <th>Blood Group</th>
                <th>Component</th>
                <th>Screening</th>
                <th>Collected / Bled</th>
                <th>Expiry Date</th>
                <th>Current Status</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($matchedUnits as $idx => $mu):
                $muBg = $mu['confirmed_blood_group'] ?: $mu['initial_blood_group'];
                $muBag = bbms_display_bag_no($mu['barcode']) ?: '—';
                $muBleed = !empty($mu['bleeding_date']) ? format_date($mu['bleeding_date']) : format_date($mu['collection_datetime']);
            ?>
            <tr>
                <td><?= $idx + 1 ?></td>
                <td class="fw-bold"><?= e($muBag) ?></td>
                <td class="fw-bold text-danger"><?= e(format_blood_group($muBg)) ?></td>
                <td><?= e($mu['comp_name']) ?> (<?= e($mu['comp_code']) ?>)</td>
                <td><?= e($mu['_method']) ?></td>
                <td><?= e($muBleed) ?></td>
                <td><?= e(format_date($mu['expiry_date'])) ?></td>
                <td><?= e($mu['inventory_status']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <div class="border rounded p-2 mb-3 small bg-white">
        <strong>Bill Particulars / Description:</strong>
        <div class="mt-1"><?= e($desc !== '' ? $desc : 'Supplier Purchase / Payable Entry') ?></div>
    </div>

    <?php
    // Parse partial payment history tags recorded in description (e.g. "[Paid PKR 3,000.00 on 24/12/2026, Rem Due PKR 1,500.00 — note]")
    $partialPayments = [];
    $partialPaidTotal = 0.0;
    if (preg_match_all('/\[Paid\s+[A-Za-z$£€]+\s*([\d,]+(?:\.\d{1,2})?)\s+on\s+(\d{2}\/\d{2}\/\d{4})(?:,\s*Rem Due\s+[A-Za-z$£€]+\s*[\d,]+(?:\.\d{1,2})?)?(?:\s*(?:—|-)\s*([^\]]+))?\]/iu', $desc, $pmMatches, PREG_SET_ORDER)) {
        foreach ($pmMatches as $pm) {
            $pAmt = (float)str_replace(',', '', $pm[1]);
            $partialPaidTotal += $pAmt;
            $partialPayments[] = [
                'amount' => $pAmt,
                'date' => $pm[2],
                'note' => trim((string)($pm[3] ?? '')),
            ];
        }
    }
    $originalBillTotal = round((float)$exp['amount'] + $partialPaidTotal, 2);
    ?>
    <div class="row align-items-end g-3">
        <div class="col-md-7">
            <div class="pay-stamp <?= $statusClass ?> mb-2 px-3 py-2" style="font-size:1.1rem;"><?= e($statusLabel) ?> &mdash; <?= format_money($exp['amount']) ?></div>
            <?php if (!empty($partialPayments)): ?>
            <div class="small text-muted mt-1">
                <strong>Payment History (ادائیگی کی تفصیل):</strong>
                <?php foreach ($partialPayments as $pp): ?>
                    <div>&bull; <?= e($pp['date']) ?> &mdash; Paid: <strong class="text-success"><?= format_money($pp['amount']) ?></strong><?= $pp['note'] !== '' ? ' (' . e($pp['note']) . ')' : '' ?></div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if (!$isDue && !empty($exp['approved_at'])): ?>
            <div class="small text-muted">Settled / Approved: <?= e(format_datetime($exp['approved_at'])) ?><?= !empty($exp['approved_by_name']) ? ' by ' . e($exp['approved_by_name']) : '' ?></div>
            <?php endif; ?>
        </div>
        <div class="col-md-5">
            <table class="table table-sm table-borderless small mb-0">
                <?php if (!empty($matchedUnits)): ?>
                <tr><td class="text-muted">Matched Bags:</td><td class="text-end fw-bold"><?= count($matchedUnits) ?></td></tr>
                <?php endif; ?>
                <?php if ($partialPaidTotal > 0.009): ?>
                <tr class="border-top"><td class="fw-bold">Original Bill Amount:</td><td class="text-end fw-bold fs-5"><?= format_money($originalBillTotal) ?></td></tr>
                <tr><td class="text-success fw-bold">Total Paid:</td><td class="text-end text-success fw-bold fs-5">- <?= format_money($partialPaidTotal) ?></td></tr>
                <tr class="border-top"><td class="<?= $isDue ? 'text-danger fw-bold' : 'text-success fw-bold' ?>"><?= $isDue ? 'Payable Balance:' : 'Balance:' ?></td><td class="text-end <?= $isDue ? 'text-danger' : 'text-success' ?> fw-bold fs-5"><?= format_money($exp['amount']) ?></td></tr>
                <?php else: ?>
                <tr class="border-top"><td class="fw-bold">Total Bill Amount:</td><td class="text-end fw-bold fs-5"><?= format_money($exp['amount']) ?></td></tr>
                <tr><td class="<?= $isDue ? 'text-danger fw-bold' : 'text-success fw-bold' ?>"><?= $isDue ? 'Payable Balance:' : 'Paid Amount:' ?></td><td class="text-end <?= $isDue ? 'text-danger' : 'text-success' ?> fw-bold fs-5"><?= format_money($exp['amount']) ?></td></tr>
                <?php endif; ?>
            </table>
        </div>
    </div>

    <div class="doc-hf-foot row mt-4 pt-2 small">
        <div class="col-6">
            <div class="border-top pt-1 text-center" style="max-width:220px;">Supplier / Party Signature</div>
        </div>
        <div class="col-6 text-end">
            <div class="border-top pt-1 text-center ms-auto" style="max-width:220px;">Entered By: <?= e($exp['created_by_name'] ?: 'Staff') ?></div>
        </div>
    </div>
</div>
</div>
</div>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    var btn = document.getElementById("btnToggleHF");
    var sheet = document.getElementById("purchaseBillSheet");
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
