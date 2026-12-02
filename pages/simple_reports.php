<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('reports.view');

$fromDate = trim((string)($_GET['from'] ?? date('Y-m-01')));
$toDate = trim((string)($_GET['to'] ?? date('Y-m-d')));
$tab = trim((string)($_GET['tab'] ?? 'sales')); // sales | stock | purchases

// Sales / Issues Summary
$salesRows = db_fetch_all(
    "SELECT bi.id AS issue_id, bi.issue_code, bi.voucher_number, bi.issue_datetime, bi.received_by,
            p.full_name AS patient_name, p.contact_phone,
            GROUP_CONCAT(CONCAT(bii.unit_barcode, ' (', bii.blood_group, ')') SEPARATOR ', ') AS bags_list,
            COUNT(bii.id) AS bag_qty,
            COALESCE(inv.total_amount, 0) AS total_amount,
            COALESCE(inv.paid_amount, 0) AS paid_amount,
            COALESCE(inv.balance_amount, 0) AS balance_amount
     FROM blood_issues bi
     INNER JOIN patients p ON p.id = bi.patient_id
     INNER JOIN blood_issue_items bii ON bii.issue_id = bi.id
     LEFT JOIN invoices inv ON inv.issue_id = bi.id AND inv.is_deleted = 0
     WHERE bi.status != 'Voided' AND DATE(bi.issue_datetime) BETWEEN ? AND ?
     GROUP BY bi.id
     ORDER BY bi.issue_datetime DESC",
    [$fromDate, $toDate]
);
$salesTotals = ['bags' => 0, 'total' => 0.0, 'paid' => 0.0, 'balance' => 0.0];
foreach ($salesRows as $sr) {
    $salesTotals['bags'] += (int)$sr['bag_qty'];
    $salesTotals['total'] += (float)$sr['total_amount'];
    $salesTotals['paid'] += (float)$sr['paid_amount'];
    $salesTotals['balance'] += (float)$sr['balance_amount'];
}

// Stock & Expiry Report (All Active & Expired Bags)
$stockRows = db_fetch_all(
    "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.inventory_status, bu.expiry_date,
            bu.collection_datetime, bu.volume_ml, bc.short_code AS comp_code, d.donor_type, d.full_name AS source_name,
            DATEDIFF(bu.expiry_date, CURDATE()) AS days_left
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     INNER JOIN donors d ON d.id = bu.donor_id
     WHERE bu.is_deleted = 0 AND bu.inventory_status IN ('Available','Reserved','Expired','Quarantine')
     ORDER BY FIELD(bu.inventory_status, 'Expired','Available','Reserved','Quarantine'), bu.expiry_date ASC"
);

// Purchases & Donations Stock-In Summary
$stockInRows = db_fetch_all(
    "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.expiry_date, bu.inventory_status,
            bu.collection_datetime, bc.short_code AS comp_code, d.donor_type, d.full_name AS source_name
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     INNER JOIN donors d ON d.id = bu.donor_id
     WHERE bu.is_deleted = 0 AND DATE(bu.collection_datetime) BETWEEN ? AND ?
     ORDER BY bu.collection_datetime DESC",
    [$fromDate, $toDate]
);

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if ($tab === 'stock') {
        $csv = array_map(fn($r) => [$r['barcode'], $r['confirmed_blood_group'] ?: $r['initial_blood_group'], $r['comp_code'], bbms_unit_screening_method((int)$r['id']), $r['source_name'], $r['expiry_date'], $r['days_left'], $r['inventory_status']], $stockRows);
        stream_csv('stock_expiry_report.csv', ['Bag #', 'Blood Group', 'Component', 'Screening', 'Source', 'Expiry Date', 'Days Left', 'Status'], $csv);
    } elseif ($tab === 'purchases') {
        $csv = array_map(fn($r) => [$r['collection_datetime'], $r['barcode'], $r['confirmed_blood_group'] ?: $r['initial_blood_group'], $r['comp_code'], $r['donor_type'], $r['source_name'], $r['expiry_date'], $r['inventory_status']], $stockInRows);
        stream_csv('stock_in_report.csv', ['Date', 'Bag #', 'Blood Group', 'Component', 'Type', 'Donor/Supplier', 'Expiry', 'Status'], $csv);
    } else {
        $csv = array_map(fn($r) => [$r['issue_datetime'], $r['voucher_number'], $r['patient_name'], $r['bags_list'], $r['bag_qty'], $r['total_amount'], $r['paid_amount'], $r['balance_amount']], $salesRows);
        stream_csv('sales_issues_report.csv', ['Date', 'Voucher #', 'Patient/Buyer', 'Bags', 'Qty', 'Total', 'Paid', 'Balance'], $csv);
    }
}

$page_title = 'Stock, Expiry & Sales Reports';
$page_subtitle = 'اسٹاک، ایکسپائری اور سیل رپورٹس — View stock bags, expiry alerts, donations/purchases, and sales';
$breadcrumbs = [['label' => 'Sales & Reports']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="bbms-card p-3 mb-3">
    <form method="get" class="row g-2 align-items-end">
        <input type="hidden" name="tab" value="<?= e($tab) ?>">
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">From Date</label>
            <input type="date" name="from" class="form-control form-control-sm" value="<?= e($fromDate) ?>">
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">To Date</label>
            <input type="date" name="to" class="form-control form-control-sm" value="<?= e($toDate) ?>">
        </div>
        <div class="col-md-6 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-blood"><i class="bi bi-funnel me-1"></i>Apply Filter</button>
            <a href="<?= e(url('pages/simple_reports.php?tab=' . urlencode($tab) . '&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate) . '&export=csv')) ?>" class="btn btn-sm btn-outline-success"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Export CSV</a>
            <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer me-1"></i>Print</button>
        </div>
    </form>
</div>

<ul class="nav nav-tabs mb-3">
    <li class="nav-item">
        <a class="nav-link <?= $tab === 'sales' ? 'active fw-bold' : '' ?>" href="<?= e(url('pages/simple_reports.php?tab=sales&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate))) ?>">
            <i class="bi bi-cash-stack me-1"></i>Sales / Blood Issued (<?= count($salesRows) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $tab === 'stock' ? 'active fw-bold' : '' ?>" href="<?= e(url('pages/simple_reports.php?tab=stock&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate))) ?>">
            <i class="bi bi-droplet-half me-1"></i>Stock &amp; Expiry Status (<?= count($stockRows) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $tab === 'purchases' ? 'active fw-bold' : '' ?>" href="<?= e(url('pages/simple_reports.php?tab=purchases&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate))) ?>">
            <i class="bi bi-box-arrow-in-down me-1"></i>Stock In: Donations &amp; Purchases (<?= count($stockInRows) ?>)
        </a>
    </li>
</ul>

<?php if ($tab === 'sales'): ?>
<div class="row g-2 mb-3">
    <div class="col-4"><div class="bbms-stat-card py-2 px-3"><div class="small text-muted">Bags Sold / Issued</div><div class="fs-4 fw-bold text-primary"><?= $salesTotals['bags'] ?></div></div></div>
    <div class="col-4"><div class="bbms-stat-card py-2 px-3"><div class="small text-muted">Total Sales Amount</div><div class="fs-4 fw-bold text-dark"><?= format_money($salesTotals['total']) ?></div></div></div>
    <div class="col-4"><div class="bbms-stat-card py-2 px-3"><div class="small text-muted">Collected / Paid</div><div class="fs-4 fw-bold text-success"><?= format_money($salesTotals['paid']) ?></div></div></div>
</div>
<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light"><tr><th>Date</th><th>Voucher #</th><th>Patient / Buyer</th><th>Bags Issued</th><th>Qty</th><th class="text-end">Total</th><th class="text-end">Paid</th><th>Report</th></tr></thead>
            <tbody>
                <?php foreach ($salesRows as $sr): ?>
                <tr>
                    <td><?= e(format_datetime($sr['issue_datetime'])) ?></td>
                    <td><code><?= e($sr['voucher_number']) ?></code></td>
                    <td><?= e($sr['patient_name']) ?><div class="text-muted" style="font-size:0.72rem;"><?= e($sr['contact_phone'] ?: '') ?></div></td>
                    <td><?= e($sr['bags_list']) ?></td>
                    <td><?= (int)$sr['bag_qty'] ?></td>
                    <td class="text-end fw-semibold"><?= format_money($sr['total_amount']) ?></td>
                    <td class="text-end text-success"><?= format_money($sr['paid_amount']) ?></td>
                    <td><a href="<?= e(url('pages/issue_report.php?id=' . (int)$sr['issue_id'])) ?>" class="btn btn-sm btn-outline-danger py-0 px-2"><i class="bi bi-printer"></i></a></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($salesRows)): ?><tr><td colspan="8" class="text-center text-muted py-4">No sales/issues in selected date range.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php elseif ($tab === 'stock'): ?>
<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light"><tr><th>Bag #</th><th>Blood Group</th><th>Comp</th><th>Screening</th><th>Source (Donor/Vendor)</th><th>Expiry Date</th><th>Days Left</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($stockRows as $st):
                    $days = (int)$st['days_left'];
                    $expBadge = $days < 0 ? '<span class="badge bg-danger">Expired</span>' : ($days <= 7 ? '<span class="badge bg-warning text-dark">' . $days . 'd left</span>' : '<span class="badge bg-success-subtle text-success">' . $days . 'd</span>');
                ?>
                <tr>
                    <td><code><?= e($st['barcode']) ?></code></td>
                    <td><?= blood_group_badge($st['confirmed_blood_group'] ?: $st['initial_blood_group']) ?></td>
                    <td><?= e($st['comp_code']) ?></td>
                    <td><span class="badge bg-light text-dark border"><?= e(bbms_unit_screening_method((int)$st['id'])) ?></span></td>
                    <td><?= e($st['source_name']) ?> <span class="text-muted">(<?= e($st['donor_type'] === 'External Purchase' ? 'Purchased' : 'Donor') ?>)</span></td>
                    <td><?= e(format_date($st['expiry_date'])) ?></td>
                    <td><?= $expBadge ?></td>
                    <td><?= status_badge($st['inventory_status']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($stockRows)): ?><tr><td colspan="8" class="text-center text-muted py-4">No active stock bags found.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php else: ?>
<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light"><tr><th>Date</th><th>Bag #</th><th>Blood Group</th><th>Comp</th><th>Screening</th><th>Type</th><th>Donor / Supplier</th><th>Expiry</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($stockInRows as $si): ?>
                <tr>
                    <td><?= e(format_datetime($si['collection_datetime'])) ?></td>
                    <td><code><?= e($si['barcode']) ?></code></td>
                    <td><?= blood_group_badge($si['confirmed_blood_group'] ?: $si['initial_blood_group']) ?></td>
                    <td><?= e($si['comp_code']) ?></td>
                    <td><span class="badge bg-light text-dark border"><?= e(bbms_unit_screening_method((int)$si['id'])) ?></span></td>
                    <td><?= e($si['donor_type'] === 'External Purchase' ? 'Bulk Purchase' : 'Donation') ?></td>
                    <td><?= e($si['source_name']) ?></td>
                    <td><?= e(format_date($si['expiry_date'])) ?></td>
                    <td><?= status_badge($si['inventory_status']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($stockInRows)): ?><tr><td colspan="9" class="text-center text-muted py-4">No stock-in records in selected date range.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
