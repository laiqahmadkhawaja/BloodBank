<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('inventory.view');

$readyUnits = db_fetch_all(
    "SELECT bu.id, bu.unit_code, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group,
            bu.volume_ml, bu.collection_datetime, bu.expiry_date, bu.notes,
            bc.code AS comp_code, bc.short_code AS comp_short,
            dnr.full_name AS donor_name, dnr.donor_type, dnr.donor_code,
            don.donation_date, don.donation_type,
            sl.location_code, sl.location_name
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     INNER JOIN donors dnr ON dnr.id = bu.donor_id
     LEFT JOIN donations don ON don.id = bu.donation_id
     LEFT JOIN storage_locations sl ON sl.id = bu.storage_location_id
     WHERE bu.is_deleted = 0
       AND bu.expiry_date >= CURDATE()
       AND bu.inventory_status = 'Available'
     ORDER BY CASE WHEN (bc.code = 'FFP' OR COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) = 'FFP') THEN 9
                  ELSE FIELD(COALESCE(bu.confirmed_blood_group, bu.initial_blood_group), 'A+','B+','O+','AB+','A-','B-','O-','AB-')
             END ASC,
             COALESCE(don.donation_date, DATE(bu.collection_datetime)) ASC,
             bu.expiry_date ASC,
             bu.id ASC"
);

$groupSummary = [];
foreach (get_blood_groups() as $bg) {
    $groupSummary[$bg] = 0;
}
$ffpCount = 0;
foreach ($readyUnits as $ru) {
    $ruBg = (string)($ru['confirmed_blood_group'] ?: $ru['initial_blood_group']);
    if ($ru['comp_code'] === 'FFP' || $ruBg === 'FFP') {
        $ffpCount++;
    } elseif (isset($groupSummary[$ruBg])) {
        $groupSummary[$ruBg]++;
    } else {
        $groupSummary[$ruBg] = 1;
    }
}

$groupRowColorMap = [
    'A+' => '#ffe4e6',
    'B+' => '#fef3c7',
    'O+' => '#dcfce7',
    'AB+' => '#ede9fe',
    'A-' => '#ffedd5',
    'B-' => '#ccfbf1',
    'O-' => '#ecfccb',
    'AB-' => '#e0e7ff',
    'FFP' => '#cff4fc',
];

$page_title = 'Ready Blood Stock Chart (' . count($readyUnits) . ' Ready)';
$page_subtitle = 'تیار اسٹاک چارٹ — Complete read-only inventory list of all currently ready blood bags';
$breadcrumbs = [
    ['label' => 'Daily Stock Report', 'url' => url('pages/daily_report.php')],
    ['label' => 'Ready Stock Chart'],
];
$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<a href="' . e(url('pages/daily_report.php')) . '" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to Daily Sheet</a>'
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark fw-semibold"><i class="bi bi-printer me-1"></i>Print Ready Stock Chart</button>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>
<style>
@page { size: A4 portrait; margin: 8mm; }
#readyChartTable tbody tr.rc-colored-row > td {
    background-color: var(--rc-row-bg, #ffffff) !important;
    color: #111827;
}
@media print {
    html, body { font-size: 10px !important; background: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .bbms-shell, .bbms-main, .bbms-content { display: block !important; min-height: 0 !important; margin: 0 !important; padding: 0 !important; animation: none !important; opacity: 1 !important; transform: none !important; }
    .bbms-card { border: 1px solid #cbd5e1 !important; box-shadow: none !important; }
    #readyChartTable th, #readyChartTable td { padding: 3px 5px !important; font-size: 9.5px !important; }
    #readyChartTable tbody tr.rc-colored-row > td { background-color: var(--rc-row-bg, #ffffff) !important; }
    .badge { border: 1px solid #94a3b8 !important; font-size: 8.5px !important; padding: 1px 4px !important; }
}
</style>

<!-- Print Header -->
<div class="d-none d-print-block mb-2 pb-2 border-bottom">
    <div class="d-flex justify-content-between align-items-end">
        <div>
            <h5 class="mb-0 fw-bold"><?= e(setting('report_center_title', setting('blood_bank_name', 'PRBC Blood Bank'))) ?></h5>
            <div class="small">Ready Blood Stock Chart &bull; Total Ready Bags: <strong><?= count($readyUnits) ?></strong></div>
        </div>
        <div class="small text-end">Printed: <strong><?= e(date('d/m/Y h:i A')) ?></strong></div>
    </div>
</div>

<!-- Group Summary Strip -->
<div class="bbms-card p-3 mb-3">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
        <div class="fs-6 fw-bold text-dark">
            <i class="bi bi-droplet-fill text-danger me-1"></i>Total Ready Bags:
            <span class="text-primary"><?= count($readyUnits) ?></span>
        </div>
        <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-dark bbms-no-print">
            <i class="bi bi-printer me-1"></i>Print Chart
        </button>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php foreach ($groupSummary as $bgCode => $bgCnt):
            $pillBg = $groupRowColorMap[$bgCode] ?? '#f8fafc';
        ?>
        <div class="border rounded px-2 py-1 small" style="background-color: <?= e($pillBg) ?>;">
            <span class="fw-bold text-danger"><?= e(format_blood_group($bgCode)) ?></span>:
            <strong class="<?= $bgCnt > 0 ? 'text-dark' : 'text-muted' ?>"><?= (int)$bgCnt ?></strong>
        </div>
        <?php endforeach; ?>
        <div class="border rounded px-2 py-1 small" style="background-color: <?= e($groupRowColorMap['FFP']) ?>;">
            <span class="fw-bold text-dark">FFP</span>:
            <strong class="text-dark"><?= (int)$ffpCount ?></strong>
        </div>
    </div>
</div>

<!-- Full Single-Page Read-Only Chart Table -->
<div class="bbms-card">
    <div class="bbms-card-header py-2 px-3">
        <span class="fw-bold"><i class="bi bi-table text-primary me-2"></i>All Ready Stock Bags Chart (Complete List)</span>
        <span class="badge bg-success"><?= count($readyUnits) ?> Ready</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered align-middle mb-0 small" id="readyChartTable">
            <thead class="table-light">
                <tr>
                    <th style="width:36px;">#</th>
                    <th>Bag #</th>
                    <th>Group</th>
                    <th>Component</th>
                    <th>Screening</th>
                    <th>Donor / Supplier</th>
                    <th>Storage</th>
                    <th>Bleed / Collected</th>
                    <th>Expiry Date</th>
                    <th>Notes</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($readyUnits as $idx => $ru):
                    $bagNo = bbms_display_bag_no($ru['barcode']);
                    $ruBg = (string)($ru['confirmed_blood_group'] ?: $ru['initial_blood_group']);
                    $isFfpRow = ($ru['comp_code'] === 'FFP' || $ruBg === 'FFP');
                    $colorKey = $isFfpRow ? 'FFP' : $ruBg;
                    $rowColor = $groupRowColorMap[$colorKey] ?? '#ffffff';
                    $screenMethod = bbms_unit_screening_method((int)$ru['id']);
                    $srcLabel = ($ru['donor_type'] === 'External Purchase') ? 'Supplier' : (($ru['donation_type'] === 'Separation Only') ? 'Separation' : 'Donor');
                    $bleedDateShow = $ru['donation_date'] ?: $ru['collection_datetime'];
                ?>
                <tr class="rc-colored-row" data-group-bucket="<?= e($colorKey) ?>" style="--rc-row-bg: <?= e($rowColor) ?>;">
                    <td class="text-muted"><?= $idx + 1 ?></td>
                    <td>
                        <?php if ($bagNo !== ''): ?>
                        <code class="fw-bold text-dark"><?= e($bagNo) ?></code>
                        <?php else: ?>
                        <span class="text-muted">&mdash;</span>
                        <?php endif; ?>
                    </td>
                    <td><?= blood_group_badge($ruBg) ?></td>
                    <td><span class="badge bg-light text-dark border"><?= e($ru['comp_short']) ?></span> <span class="text-muted">(<?= (int)$ru['volume_ml'] ?>mL)</span></td>
                    <td><span class="badge bg-light text-dark border"><?= e($screenMethod) ?></span></td>
                    <td>
                        <span class="fw-semibold"><?= e($ru['donor_name']) ?></span>
                        <small class="text-muted">(<?= e($srcLabel) ?>)</small>
                    </td>
                    <td><?= $ru['location_code'] ? e($ru['location_code']) : '<span class="text-muted">&mdash;</span>' ?></td>
                    <td class="text-nowrap"><?= e(format_date($bleedDateShow)) ?></td>
                    <td class="text-nowrap"><?= e(format_date($ru['expiry_date'])) ?></td>
                    <td class="text-muted"><?= e($ru['notes'] ?: '—') ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($readyUnits)): ?>
                <tr><td colspan="10" class="text-center text-muted py-4">No Ready blood bags currently in Available stock.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
