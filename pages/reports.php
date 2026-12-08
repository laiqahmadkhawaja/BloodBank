<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('reports.view');

$reportKey = $_GET['report'] ?? 'inventory_stock';
$dateFrom = trim((string)($_GET['from'] ?? date('Y-m-01')));
$dateTo = trim((string)($_GET['to'] ?? date('Y-m-d')));
$bgFilter = trim((string)($_GET['blood_group'] ?? ''));
$bloodGroups = get_blood_groups();

$reportCatalog = [
    'donor_summary'     => ['cat' => 'Donor Reports', 'title' => 'Donor Activity & Group Summary'],
    'donor_deferrals'   => ['cat' => 'Donor Reports', 'title' => 'Donor Deferral Report'],
    'collections'       => ['cat' => 'Collection Reports', 'title' => 'Blood Collection Register'],
    'lab_screening'     => ['cat' => 'Laboratory Reports', 'title' => 'Laboratory Screening & Grouping Status'],
    'inventory_stock'   => ['cat' => 'Inventory Reports', 'title' => 'Current Available & Group/Component Stock'],
    'inventory_expiring'=> ['cat' => 'Inventory Reports', 'title' => 'Expiring & Expired Inventory'],
    'movement_ledger'   => ['cat' => 'Inventory Reports', 'title' => 'Stock Movement Ledger'],
    'wastage_discard'   => ['cat' => 'Inventory Reports', 'title' => 'Wastage & Discard Report'],
    'requests_summary'  => ['cat' => 'Blood Request Reports', 'title' => 'Hospital & Emergency Requests Report'],
    'issue_register'    => ['cat' => 'Issue Reports', 'title' => 'Blood Issue & Traceability Register'],
    'crossmatch_report' => ['cat' => 'Issue Reports', 'title' => 'Cross-Match & Return Report'],
    'finance_summary'   => ['cat' => 'Financial Reports', 'title' => 'Collection, Receivables & Expense Statement'],
];

if (!isset($reportCatalog[$reportKey])) {
    $reportKey = 'inventory_stock';
}

$headers = [];
$rows = [];

switch ($reportKey) {
    case 'donor_summary':
        $headers = ['Donor ID', 'Full Name', 'Blood Group', 'City', 'Type', 'Total Donations', 'Last Donation', 'Status'];
        $sql = "SELECT donor_code, full_name, blood_group, city, donor_type, total_donations, last_donation_date, status FROM donors WHERE is_deleted=0";
        $p = [];
        if ($bgFilter !== '') { $sql .= " AND blood_group=?"; $p[] = $bgFilter; }
        $sql .= " ORDER BY total_donations DESC, id DESC LIMIT 500";
        $rows = array_map('array_values', db_fetch_all($sql, $p));
        break;

    case 'donor_deferrals':
        $headers = ['Donor ID', 'Name', 'Type', 'Reason', 'Deferral Date', 'Expected Return', 'Status'];
        $rows = array_map('array_values', db_fetch_all(
            "SELECT d.donor_code, d.full_name, dd.deferral_type, dd.reason_text, dd.deferral_date, dd.expected_return_date, dd.status
             FROM donor_deferrals dd INNER JOIN donors d ON d.id = dd.donor_id
             WHERE dd.deferral_date BETWEEN ? AND ? ORDER BY dd.id DESC",
            [$dateFrom, $dateTo]
        ));
        break;

    case 'collections':
        $headers = ['Donation #', 'Date', 'Donor ID', 'Donor Name', 'Blood Group', 'Type', 'Location', 'Status'];
        $sql = "SELECT dn.donation_code, dn.donation_date, d.donor_code, d.full_name, d.blood_group, dn.donation_type, dn.collection_location, dn.status
                FROM donations dn INNER JOIN donors d ON d.id = dn.donor_id WHERE dn.is_deleted=0 AND dn.donation_date BETWEEN ? AND ?";
        $p = [$dateFrom, $dateTo];
        if ($bgFilter !== '') { $sql .= " AND d.blood_group=?"; $p[] = $bgFilter; }
        $sql .= " ORDER BY dn.id DESC";
        $rows = array_map('array_values', db_fetch_all($sql, $p));
        break;

    case 'lab_screening':
        $canViewReactive = has_perm('laboratory.view_restricted');
        $headers = ['Unit Barcode', 'Collected', 'Blood Group', 'Group Status', 'Testing Status', 'Reactive Count (Restricted)', 'Inventory Status'];
        $raw = db_fetch_all(
            "SELECT bu.barcode, bu.collection_datetime, COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) AS bg, bu.group_status, bu.testing_status,
                    (SELECT COUNT(*) FROM blood_unit_tests but WHERE but.blood_unit_id = bu.id AND but.result = 'Reactive') AS react_cnt,
                    bu.inventory_status
             FROM blood_units bu WHERE bu.is_deleted=0 AND DATE(bu.collection_datetime) BETWEEN ? AND ? ORDER BY bu.id DESC",
            [$dateFrom, $dateTo]
        );
        foreach ($raw as $r) {
            $r['react_cnt'] = $canViewReactive ? $r['react_cnt'] : ($r['react_cnt'] > 0 ? 'Restricted' : '0');
            $rows[] = array_values($r);
        }
        break;

    case 'inventory_stock':
        $headers = ['Blood Group', 'Component', 'Available Units', 'Reserved Units', 'Quarantined / Testing', 'Total Active'];
        $sql = "SELECT COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) AS bg, bc.name AS comp,
                    SUM(CASE WHEN bu.inventory_status='Available' AND bu.expiry_date>=CURDATE() THEN 1 ELSE 0 END) AS avail_cnt,
                    SUM(CASE WHEN bu.inventory_status='Reserved' AND bu.expiry_date>=CURDATE() THEN 1 ELSE 0 END) AS resv_cnt,
                    SUM(CASE WHEN bu.inventory_status IN ('Quarantine','Testing Pending','Returned Pending Inspection') THEN 1 ELSE 0 END) AS quar_cnt,
                    COUNT(*) AS total_cnt
                FROM blood_units bu INNER JOIN blood_components bc ON bc.id = bu.component_id
                WHERE bu.is_deleted=0 AND bu.inventory_status NOT IN ('Issued','Discarded','Expired','Transferred')";
        $p = [];
        if ($bgFilter !== '') { $sql .= " AND COALESCE(bu.confirmed_blood_group, bu.initial_blood_group)=?"; $p[] = $bgFilter; }
        $sql .= " GROUP BY bg, bc.name ORDER BY bg ASC, bc.name ASC";
        $rows = array_map('array_values', db_fetch_all($sql, $p));
        break;

    case 'inventory_expiring':
        $headers = ['Barcode', 'Blood Group', 'Component', 'Storage', 'Expiry Date', 'Days Remaining', 'Status'];
        $rows = array_map('array_values', db_fetch_all(
            "SELECT bu.barcode, COALESCE(bu.confirmed_blood_group, bu.initial_blood_group), bc.name, COALESCE(sl.location_name,'—'), bu.expiry_date, DATEDIFF(bu.expiry_date, CURDATE()), bu.inventory_status
             FROM blood_units bu INNER JOIN blood_components bc ON bc.id = bu.component_id LEFT JOIN storage_locations sl ON sl.id = bu.storage_location_id
             WHERE bu.is_deleted=0 AND bu.inventory_status IN ('Available','Reserved','Expired') AND bu.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
             ORDER BY bu.expiry_date ASC"
        ));
        break;

    case 'movement_ledger':
        $headers = ['Movement #', 'Date/Time', 'Unit Barcode', 'Type', 'From -> To Status', 'Actor', 'Reason'];
        $rows = array_map('array_values', db_fetch_all(
            "SELECT im.movement_code, im.transaction_at, bu.barcode, im.transaction_type, CONCAT(COALESCE(im.from_status,'NEW'),' -> ',im.to_status), COALESCE(u.full_name,'System'), COALESCE(im.reason,'—')
             FROM inventory_movements im INNER JOIN blood_units bu ON bu.id = im.blood_unit_id LEFT JOIN users u ON u.id = im.user_id
             WHERE DATE(im.transaction_at) BETWEEN ? AND ? ORDER BY im.id DESC LIMIT 500",
            [$dateFrom, $dateTo]
        ));
        break;

    case 'wastage_discard':
        $headers = ['Discard #', 'Date/Time', 'Unit Barcode', 'Blood Group', 'Component', 'Reason Category', 'Details', 'Status'];
        $rows = array_map('array_values', db_fetch_all(
            "SELECT bd.discard_code, bd.discard_datetime, bu.barcode, bd.blood_group, bc.name, bd.reason_category, bd.reason_details, bd.status
             FROM blood_discards bd INNER JOIN blood_units bu ON bu.id = bd.blood_unit_id INNER JOIN blood_components bc ON bc.id = bd.component_id
             WHERE DATE(bd.discard_datetime) BETWEEN ? AND ? ORDER BY bd.id DESC",
            [$dateFrom, $dateTo]
        ));
        break;

    case 'requests_summary':
        $headers = ['Request #', 'Date', 'Hospital', 'Patient', 'Group', 'Component', 'Priority', 'Req / Fulfilled', 'Status'];
        $rows = array_map('array_values', db_fetch_all(
            "SELECT br.request_code, br.request_datetime, h.hospital_name, p.full_name, br.blood_group, bc.short_code, br.priority, CONCAT(br.units_requested,' / ',br.units_fulfilled), br.status
             FROM blood_requests br INNER JOIN hospitals h ON h.id = br.hospital_id INNER JOIN patients p ON p.id = br.patient_id INNER JOIN blood_components bc ON bc.id = br.component_id
             WHERE br.is_deleted=0 AND DATE(br.request_datetime) BETWEEN ? AND ? ORDER BY br.id DESC",
            [$dateFrom, $dateTo]
        ));
        break;

    case 'issue_register':
        $headers = ['Issue #', 'Voucher #', 'Date/Time', 'Hospital', 'Patient', 'Unit Barcode', 'Group', 'Component', 'Received By'];
        $rows = array_map('array_values', db_fetch_all(
            "SELECT bi.issue_code, bi.voucher_number, bi.issue_datetime, h.hospital_name, p.full_name, bii.unit_barcode, bii.blood_group, bc.name, bi.received_by
             FROM blood_issues bi INNER JOIN blood_issue_items bii ON bii.issue_id = bi.id INNER JOIN hospitals h ON h.id = bi.hospital_id INNER JOIN patients p ON p.id = bi.patient_id INNER JOIN blood_components bc ON bc.id = bii.component_id
             WHERE DATE(bi.issue_datetime) BETWEEN ? AND ? ORDER BY bi.id DESC",
            [$dateFrom, $dateTo]
        ));
        break;

    case 'crossmatch_report':
        $headers = ['XM #', 'Date/Time', 'Request #', 'Patient', 'Unit Barcode', 'Result', 'Valid Until'];
        $rows = array_map('array_values', db_fetch_all(
            "SELECT xm.crossmatch_code, xm.test_datetime, br.request_code, p.full_name, bu.barcode, xm.result, xm.valid_until
             FROM crossmatch_records xm INNER JOIN blood_requests br ON br.id = xm.request_id INNER JOIN patients p ON p.id = xm.patient_id INNER JOIN blood_units bu ON bu.id = xm.blood_unit_id
             WHERE DATE(xm.test_datetime) BETWEEN ? AND ? ORDER BY xm.id DESC",
            [$dateFrom, $dateTo]
        ));
        break;

    case 'finance_summary':
        $headers = ['Category / Metric', 'Record Count', 'Amount (' . setting('currency_symbol', 'PKR') . ')'];
        $invoiced = db_fetch_one("SELECT COUNT(*) AS c, COALESCE(SUM(total_amount),0) AS s FROM invoices WHERE is_deleted=0 AND status!='Voided' AND invoice_date BETWEEN ? AND ?", [$dateFrom, $dateTo]);
        $collected = db_fetch_one("SELECT COUNT(*) AS c, COALESCE(SUM(IF(is_refund=1,-amount,amount)),0) AS s FROM payments WHERE status='Completed' AND payment_date BETWEEN ? AND ?", [$dateFrom, $dateTo]);
        $receiv = db_fetch_one("SELECT COUNT(*) AS c, COALESCE(SUM(balance_amount),0) AS s FROM invoices WHERE is_deleted=0 AND status NOT IN ('Voided','Paid')");
        $exp = db_fetch_one("SELECT COUNT(*) AS c, COALESCE(SUM(amount),0) AS s FROM expenses WHERE is_deleted=0 AND status='Approved' AND expense_date BETWEEN ? AND ?", [$dateFrom, $dateTo]);
        $rows = [
            ['Total Invoiced (Period)', (int)$invoiced['c'], number_format((float)$invoiced['s'], 2)],
            ['Total Payments Collected (Period)', (int)$collected['c'], number_format((float)$collected['s'], 2)],
            ['Outstanding Hospital Receivables (All Time)', (int)$receiv['c'], number_format((float)$receiv['s'], 2)],
            ['Approved Operational Expenses (Period)', (int)$exp['c'], number_format((float)$exp['s'], 2)],
            ['Net Cash Flow (Collected - Expenses)', '—', number_format((float)$collected['s'] - (float)$exp['s'], 2)],
        ];
        break;
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    require_perm('reports.export');
    stream_csv($reportKey . '_' . date('Ymd') . '.csv', $headers, $rows, 'reports');
}

$page_title = 'Reports & Operational Analytics';
$page_subtitle = $reportCatalog[$reportKey]['title'];
$breadcrumbs = [['label' => 'Reports & Analytics'], ['label' => $reportCatalog[$reportKey]['title']]];
$page_actions = '';
if (has_perm('reports.print')) {
    $page_actions .= '<button onclick="window.print()" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer me-1"></i>Print</button>';
}
if (has_perm('reports.export')) {
    $page_actions .= '<a href="' . e(url('pages/reports.php?' . http_build_query(array_merge($_GET, ['export' => 'csv'])))) . '" class="btn btn-sm btn-outline-success"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Export Excel/CSV</a>';
}
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <div class="col-lg-3 bbms-no-print">
        <div class="bbms-card p-2">
            <?php
            $lastCat = '';
            foreach ($reportCatalog as $rKey => $rMeta):
                if ($rMeta['cat'] !== $lastCat) {
                    $lastCat = $rMeta['cat'];
                    echo '<div class="px-2 pt-2 pb-1 text-uppercase text-muted fw-bold" style="font-size:0.7rem;">' . e($lastCat) . '</div>';
                }
            ?>
            <a href="<?= e(url('pages/reports.php?report=' . $rKey . '&from=' . urlencode($dateFrom) . '&to=' . urlencode($dateTo))) ?>"
               class="d-block px-2 py-1 rounded text-decoration-none small <?= $reportKey === $rKey ? 'bg-danger text-white fw-semibold' : 'text-dark' ?>">
                <?= e($rMeta['title']) ?>
            </a>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="col-lg-9">
        <div class="bbms-card p-3 mb-3 bbms-no-print">
            <form method="get" class="row g-2 align-items-end">
                <input type="hidden" name="report" value="<?= e($reportKey) ?>">
                <div class="col-md-3"><label class="form-label small fw-semibold">From Date</label><input type="date" name="from" class="form-control form-control-sm" value="<?= e($dateFrom) ?>"></div>
                <div class="col-md-3"><label class="form-label small fw-semibold">To Date</label><input type="date" name="to" class="form-control form-control-sm" value="<?= e($dateTo) ?>"></div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">Blood Group</label>
                    <select name="blood_group" class="form-select form-select-sm">
                        <option value="">All</option>
                        <?php foreach ($bloodGroups as $bg): ?><option value="<?= e($bg) ?>" <?= $bgFilter === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3"><button type="submit" class="btn btn-sm btn-blood w-100">Run Report</button></div>
            </form>
        </div>

        <div class="bbms-card">
            <div class="bbms-card-header">
                <span><?= e($reportCatalog[$reportKey]['title']) ?> (<?= count($rows) ?> rows)</span>
                <span class="small text-muted fw-normal">Period: <?= format_date($dateFrom) ?> &ndash; <?= format_date($dateTo) ?></span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-striped align-middle mb-0 small">
                    <thead><tr><?php foreach ($headers as $h): ?><th><?= e($h) ?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                    <?php if (empty($rows)): ?>
                        <tr><td colspan="<?= count($headers) ?>" class="text-center text-muted py-4">No data for selected report parameters.</td></tr>
                    <?php else: foreach ($rows as $row): ?>
                        <tr><?php foreach ($row as $cell): ?><td><?= e($cell) ?></td><?php endforeach; ?></tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
