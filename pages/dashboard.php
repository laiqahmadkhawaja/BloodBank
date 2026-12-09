<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('dashboard.view');

// Auto-mark expired active inventory units transactionally so expired stock is never shown as Available
$expiredRows = db_fetch_all(
    "SELECT id, unit_code, inventory_status, storage_location_id
     FROM blood_units
     WHERE is_deleted = 0 AND expiry_date < CURDATE()
       AND inventory_status IN ('Available','Reserved','Quarantine','Testing Pending','Processing')"
);
if (!empty($expiredRows)) {
    db_begin();
    try {
        foreach ($expiredRows as $er) {
            db_exec("UPDATE blood_units SET inventory_status = 'Expired', is_reserved = 0, reserved_for_request_id = NULL WHERE id = ?", [(int)$er['id']], 'i');
            record_inventory_movement([
                'blood_unit_id' => (int)$er['id'],
                'from_status' => $er['inventory_status'],
                'to_status' => 'Expired',
                'from_location_id' => $er['storage_location_id'],
                'to_location_id' => $er['storage_location_id'],
                'transaction_type' => 'Expiry',
                'quantity' => 1,
                'reference_type' => 'system_expiry',
                'reference_code' => $er['unit_code'],
                'reason' => 'Unit passed expiry date',
            ]);
        }
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        error_log('[BBMS Auto Expiry] ' . $e->getMessage());
    }
}

$simpleMode = is_simple_mode();
$expUrgentDays = (int)setting('expiry_alert_days_urgent', 7);
$expPrimaryDays = (int)setting('expiry_alert_days_primary', 30);

// Inventory summary KPIs
$invSummary = db_fetch_one(
    "SELECT
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS total_available,
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bc.code = 'WB' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS wb_units,
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bc.code = 'PRBC' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS prbc_units,
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bc.code = 'PLT' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS plt_units,
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bc.code IN ('FFP','PLS') AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS plasma_units,
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bc.code = 'CRYO' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS cryo_units,
        SUM(CASE WHEN bu.inventory_status = 'Reserved' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS reserved_units,
        SUM(CASE WHEN bu.inventory_status IN ('Quarantine','Testing Pending','Returned Pending Inspection') THEN 1 ELSE 0 END) AS quarantined_units,
        SUM(CASE WHEN bu.inventory_status = 'Expired' THEN 1 ELSE 0 END) AS expired_units,
        SUM(CASE WHEN bu.inventory_status IN ('Available','Reserved') AND bu.expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY) THEN 1 ELSE 0 END) AS exp_7_days,
        SUM(CASE WHEN bu.inventory_status IN ('Available','Reserved') AND bu.expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY) THEN 1 ELSE 0 END) AS exp_30_days
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0",
    [$expUrgentDays, $expPrimaryDays],
    'ii'
) ?: [];

$bgLookups = get_lookups('blood_group');
$bgCountsRaw = db_fetch_all(
    "SELECT COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) AS bg,
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS available_qty,
        SUM(CASE WHEN bu.inventory_status = 'Reserved' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS reserved_qty,
        SUM(CASE WHEN bu.inventory_status IN ('Available','Reserved') AND bu.expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY) THEN 1 ELSE 0 END) AS expiring_soon
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0
       AND bc.code != 'FFP'
       AND COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) != 'FFP'
     GROUP BY COALESCE(bu.confirmed_blood_group, bu.initial_blood_group)",
    [$expUrgentDays],
    'i'
);
$bgMap = [];
foreach ($bgCountsRaw as $r) {
    $bgMap[$r['bg']] = $r;
}
$ffpCompId = (int)(db_fetch_val("SELECT id FROM blood_components WHERE code = 'FFP' AND is_deleted = 0 LIMIT 1") ?: 0);
$ffpAvailableCount = (int)db_fetch_val(
    "SELECT COUNT(*) FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0 AND bu.inventory_status = 'Available' AND bu.expiry_date >= CURDATE()
       AND (bc.code = 'FFP' OR COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) = 'FFP')"
);
$posBgLookups = array_values(array_filter($bgLookups, fn($x) => !str_ends_with($x['item_code'], '-')));
$negBgLookups = array_values(array_filter($bgLookups, fn($x) => str_ends_with($x['item_code'], '-')));

$donorStats = db_fetch_one(
    "SELECT COUNT(*) AS total_donors, SUM(CASE WHEN status = 'Active' THEN 1 ELSE 0 END) AS active_donors, SUM(CASE WHEN status IN ('Deferred','Permanently Deferred') THEN 1 ELSE 0 END) AS deferred_donors FROM donors WHERE is_deleted = 0"
) ?: [];

$donStats = db_fetch_one(
    "SELECT SUM(CASE WHEN donation_date = CURDATE() AND status = 'Collected' THEN 1 ELSE 0 END) AS donations_today, SUM(CASE WHEN YEAR(donation_date) = YEAR(CURDATE()) AND MONTH(donation_date) = MONTH(CURDATE()) AND status = 'Collected' THEN 1 ELSE 0 END) AS donations_month FROM donations WHERE is_deleted = 0"
) ?: [];

$reqStats = db_fetch_one(
    "SELECT SUM(CASE WHEN DATE(request_datetime) = CURDATE() THEN 1 ELSE 0 END) AS requests_today, SUM(CASE WHEN status IN ('Submitted','Pending Approval','Approved','Partially Fulfilled') THEN 1 ELSE 0 END) AS pending_requests, SUM(CASE WHEN priority = 'Emergency' AND status IN ('Submitted','Pending Approval','Approved','Partially Fulfilled') THEN 1 ELSE 0 END) AS emergency_requests FROM blood_requests WHERE is_deleted = 0"
) ?: [];

$issueStats = db_fetch_one(
    "SELECT SUM(CASE WHEN DATE(bi.issue_datetime) = CURDATE() THEN bii.quantity ELSE 0 END) AS issued_today, SUM(CASE WHEN YEAR(bi.issue_datetime) = YEAR(CURDATE()) AND MONTH(bi.issue_datetime) = MONTH(CURDATE()) THEN bii.quantity ELSE 0 END) AS issued_month FROM blood_issue_items bii INNER JOIN blood_issues bi ON bi.id = bii.issue_id WHERE bi.status != 'Voided'"
) ?: [];

$wastageTotal = (int)db_fetch_val("SELECT COUNT(*) FROM blood_units WHERE is_deleted = 0 AND inventory_status IN ('Discarded','Expired')");
$openTempAlerts = (int)db_fetch_val("SELECT COUNT(*) FROM temperature_alerts WHERE status != 'Resolved'");
$pendingStockCount = bbms_get_pending_stock_count();
$consumableItems = $simpleMode ? bbms_get_consumables() : [];

$recentRequests = db_fetch_all(
    "SELECT br.id, br.request_code, br.blood_group, br.units_requested, br.units_fulfilled, br.priority, br.status, br.request_datetime,
            h.hospital_name, p.full_name AS patient_name, bc.name AS component_name, bc.short_code AS component_code
     FROM blood_requests br
     INNER JOIN hospitals h ON h.id = br.hospital_id
     INNER JOIN patients p ON p.id = br.patient_id
     INNER JOIN blood_components bc ON bc.id = br.component_id
     WHERE br.is_deleted = 0 AND br.status IN ('Submitted','Pending Approval','Approved','Partially Fulfilled')
     ORDER BY FIELD(br.priority,'Emergency','Urgent','Routine'), br.request_datetime DESC
     LIMIT 8"
);

$page_title = $simpleMode ? 'Welcome to ' . setting('blood_bank_short_name', 'Blood Bank') : 'Operational Dashboard';
$page_subtitle = $simpleMode ? 'آسان بلڈ بینک سسٹم — Quick blood availability, donor help, and requests' : 'Real-time blood unit traceability, stock thresholds, and clinical demand';
$breadcrumbs = [['label' => $simpleMode ? 'Home' : 'Dashboard']];

include __DIR__ . '/../includes/layout_start.php';
?>

<?php if ($openTempAlerts > 0): ?>
<div class="alert alert-danger d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
    <div><i class="bi bi-thermometer-high me-2"></i><strong>Cold Chain Alert:</strong> <?= $openTempAlerts ?> unresolved temperature alert(s).</div>
    <?php if (has_perm('cold_chain.view')): ?><a href="<?= e(url('pages/storage_locations.php')) ?>" class="btn btn-sm btn-danger">Check Cold Chain</a><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($simpleMode): ?>
<!-- SIMPLE, EASY STRAIGHTFORWARD HOME SCREEN -->
<div class="row g-3 mb-3">
    <?php if (has_perm('inventory.create')): ?>
    <div class="col-6 col-md-4 col-lg">
        <a href="<?= e(url('pages/stock_purchase.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-primary-subtle text-center p-3 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-primary-subtle text-primary mb-2" style="width:52px;height:52px;"><i class="bi bi-bag-plus fs-4"></i></div>
                <div class="fw-bold text-dark fs-6">Stock In (Bulk Buy)</div>
                <div class="small text-muted">اکٹھا بلڈ خریدیں</div>
            </div>
        </a>
    </div>
    <?php endif; ?>
    <?php if (has_perm('issues.view')): ?>
    <div class="col-6 col-md-4 col-lg">
        <a href="<?= e(url('pages/quick_issue.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-danger-subtle text-center p-3 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger-subtle text-danger mb-2" style="width:52px;height:52px;"><i class="bi bi-file-earmark-medical fs-4"></i></div>
                <div class="fw-bold text-dark fs-6">Patient Issue &amp; Report</div>
                <div class="small text-muted">مریض + کراس میچ رپورٹ</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-4 col-lg">
        <a href="<?= e(url('pages/bulk_sale.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-warning-subtle text-center p-3 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-warning-subtle text-warning mb-2" style="width:52px;height:52px;"><i class="bi bi-truck fs-4"></i></div>
                <div class="fw-bold text-dark fs-6">Bulk Stock Out</div>
                <div class="small text-muted">پارٹی / ہسپتال بل سیل</div>
            </div>
        </a>
    </div>
    <?php endif; ?>
    <?php if (has_perm('donations.create')): ?>
    <div class="col-6 col-md-6 col-lg">
        <a href="<?= e(url('pages/quick_donate.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-danger-subtle text-center p-3 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger-subtle text-danger mb-2" style="width:52px;height:52px;"><i class="bi bi-heart-pulse fs-4"></i></div>
                <div class="fw-bold text-dark fs-6">Donor Entry</div>
                <div class="small text-muted">ڈونر انٹری (+ اسٹاک)</div>
            </div>
        </a>
    </div>
    <?php endif; ?>
    <div class="col-6 col-md-6 col-lg">
        <a href="<?= e(url('pages/simple_reports.php?tab=stock')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-success-subtle text-center p-3 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-success-subtle text-success mb-2" style="width:52px;height:52px;"><i class="bi bi-bar-chart-line fs-4"></i></div>
                <div class="fw-bold text-dark fs-6">Stock, Expiry &amp; Sales</div>
                <div class="small text-muted">رپورٹس اور ایکسپائری</div>
            </div>
        </a>
    </div>
</div>

<?php if ($pendingStockCount > 0 && has_perm('inventory.view')): ?>
<div class="alert alert-warning d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
    <div><i class="bi bi-hourglass-split me-2"></i><strong>Pending Stock (پینڈنگ اسٹاک):</strong> <?= $pendingStockCount ?> blood bag(s) waiting for verification before entering Available Stock.</div>
    <a href="<?= e(url('pages/pending_stock.php')) ?>" class="btn btn-sm btn-dark">Review &amp; Approve</a>
</div>
<?php endif; ?>

<?php if (has_perm('inventory.view')): ?>
<div class="bbms-card mb-3">
    <div class="bbms-card-header py-2">
        <span><i class="bi bi-box2-heart text-primary me-2"></i>Consumable Items Stock (CPD Bags &amp; Screening Kits)</span>
        <a href="<?= e(url('pages/consumables.php')) ?>" class="btn btn-sm btn-outline-primary py-0 px-2"><i class="bi bi-plus-circle me-1"></i>Manage / Add Stock</a>
    </div>
    <div class="p-2 px-3">
        <div class="row g-2">
            <?php foreach ($consumableItems as $ci):
                $cQty = (int)$ci['quantity'];
                $cLow = (int)$ci['low_threshold'];
                $cColor = $cQty === 0 ? 'text-danger' : ($cQty <= $cLow ? 'text-warning' : 'text-success');
            ?>
            <div class="col-6 col-sm-4 col-md-2">
                <a href="<?= e(url('pages/consumables.php')) ?>" class="text-decoration-none">
                    <div class="border rounded p-2 text-center bg-light-subtle h-100">
                        <div class="small fw-semibold text-dark text-truncate" title="<?= e($ci['item_name']) ?>"><?= e($ci['item_name']) ?></div>
                        <div class="fs-4 fw-bold <?= $cColor ?> lh-sm my-1"><?= $cQty ?></div>
                        <div class="text-muted" style="font-size:0.7rem;"><?= e($ci['unit_label']) ?></div>
                    </div>
                </a>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- 4 Clean Summary Numbers -->
<div class="row g-3 mb-3">
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card">
            <div class="text-muted small">Ready Blood Bags</div>
            <div class="fs-2 fw-bold text-success"><?= max(0, (int)($invSummary['total_available'] ?? 0) - $ffpAvailableCount) ?></div>
            <div class="small text-muted">FFP Ready: <strong><?= $ffpAvailableCount ?></strong></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card">
            <div class="text-muted small">Active Donors</div>
            <div class="fs-2 fw-bold text-primary"><?= (int)($donorStats['active_donors'] ?? 0) ?></div>
            <div class="small text-muted">Registered Lifesavers</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card">
            <div class="text-muted small">Open Requests</div>
            <div class="fs-2 fw-bold text-danger"><?= (int)($reqStats['pending_requests'] ?? 0) ?></div>
            <div class="small text-muted">Emergency: <?= (int)($reqStats['emergency_requests'] ?? 0) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card">
            <div class="text-muted small">Expiring in <?= $expUrgentDays ?> Days</div>
            <div class="fs-2 fw-bold text-warning"><?= (int)($invSummary['exp_7_days'] ?? 0) ?></div>
            <div class="small text-muted">Use Priority (FEFO)</div>
        </div>
    </div>
</div>

<!-- Simple 8 Blood Group Availability Grid (Symmetrical: +ve Left / -ve Right on mobile, 4x2 on desktop) -->
<?php
$renderSimpleBgTile = function (array $bgItem) use ($bgMap): string {
    $bgCode = $bgItem['item_code'];
    $avail = (int)($bgMap[$bgCode]['available_qty'] ?? 0);
    $critThresh = (int)($bgItem['meta']['critical_threshold'] ?? 2);
    $lowThresh = (int)($bgItem['meta']['low_threshold'] ?? 5);
    $badge = $avail === 0
        ? '<span class="badge bg-danger">Out of Stock</span>'
        : ($avail <= $critThresh ? '<span class="badge bg-danger">Very Low</span>' : ($avail <= $lowThresh ? '<span class="badge bg-warning text-dark">Low</span>' : '<span class="badge bg-success-subtle text-success">Available</span>'));
    $levelCls = $avail <= $critThresh ? 'level-critical' : ($avail <= $lowThresh ? 'level-low' : '');
    $html = '<div class="col-12 col-md-3"><div class="bbms-blood-tile text-center ' . $levelCls . '">';
    $html .= '<div class="d-flex justify-content-between align-items-center gap-1 mb-1">';
    $html .= '<span class="fw-bold text-danger text-nowrap" style="font-size:clamp(1.02rem,4vw,1.35rem);">' . e(format_blood_group($bgCode)) . '</span>';
    $html .= $badge . '</div>';
    $html .= '<div class="fs-5 fw-bold my-1">' . $avail . ' <span class="small fw-normal text-muted">Bag' . ($avail === 1 ? '' : 's') . ' Ready</span></div>';
    $html .= '<div class="d-flex gap-1 mt-2">';
    $html .= '<a href="' . e(url('pages/inventory.php?blood_group=' . urlencode($bgCode) . '&status=Available')) . '" class="btn btn-sm btn-outline-dark flex-fill">Bags</a>';
    if (has_perm('emergency_finder.view')) {
        $html .= '<a href="' . e(url('pages/emergency_finder.php?blood_group=' . urlencode($bgCode))) . '" class="btn btn-sm btn-outline-danger flex-fill">Donors</a>';
    }
    $html .= '</div></div></div>';
    return $html;
};
?>
<div class="bbms-card mb-3">
    <div class="bbms-card-header">
        <span><i class="bi bi-droplet-fill text-danger me-2"></i>Blood Available Right Now (دستیاب بلڈ گروپس)</span>
        <div class="d-flex gap-2">
            <?php if (has_perm('inventory.create')): ?>
            <a href="<?= e(url('pages/separation_only.php')) ?>" class="btn btn-sm btn-outline-danger"><i class="bi bi-layers-half me-1"></i>Separation Only</a>
            <?php endif; ?>
            <a href="<?= e(url('pages/inventory.php?status=Available')) ?>" class="btn btn-sm btn-outline-secondary">View All Bags</a>
        </div>
    </div>
    <div class="p-3">
        <div class="row g-2">
            <div class="col-6 col-md-12">
                <div class="row g-2">
                    <?php foreach ($posBgLookups as $bgItem): echo $renderSimpleBgTile($bgItem); endforeach; ?>
                </div>
            </div>
            <div class="col-6 col-md-12">
                <div class="row g-2">
                    <?php foreach ($negBgLookups as $bgItem): echo $renderSimpleBgTile($bgItem); endforeach; ?>
                </div>
            </div>
        </div>

        <div class="mt-3 p-2 px-3 rounded border border-info-subtle bg-info-subtle d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <span class="badge bg-info text-dark me-2">FFP</span>
                <strong>Fresh Frozen Plasma (Separate Stock):</strong>
                <span class="fs-5 fw-bold text-dark ms-1"><?= $ffpAvailableCount ?></span>
                <span class="small text-muted">Bag<?= $ffpAvailableCount === 1 ? '' : 's' ?> Ready</span>
            </div>
            <div class="d-flex gap-2">
                <?php if ($ffpCompId > 0): ?>
                <a href="<?= e(url('pages/inventory.php?component_id=' . $ffpCompId . '&status=Available')) ?>" class="btn btn-sm btn-outline-dark">View FFP</a>
                <?php endif; ?>
                <?php if (has_perm('inventory.create')): ?>
                <a href="<?= e(url('pages/stock_purchase.php?preset=ffp')) ?>" class="btn btn-sm btn-primary"><i class="bi bi-plus-circle me-1"></i>Add FFP</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Simple Pending Blood Requests -->
<div class="bbms-card">
    <div class="bbms-card-header">
        <span><i class="bi bi-journal-medical text-danger me-2"></i>People Waiting for Blood</span>
        <?php if (has_perm('requests.create')): ?>
        <a href="<?= e(url('pages/requests.php?action=new')) ?>" class="btn btn-sm btn-blood">+ New Request</a>
        <?php endif; ?>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
            <thead><tr><th>Patient &amp; Hospital</th><th>Blood Needed</th><th>Urgency</th><th>Status</th><th>Next Step</th></tr></thead>
            <tbody>
            <?php if (empty($recentRequests)): ?>
                <tr><td colspan="5" class="text-center text-muted py-4">No pending blood requests right now.</td></tr>
            <?php else: foreach ($recentRequests as $rq): ?>
                <tr>
                    <td>
                        <div class="fw-bold"><?= e($rq['patient_name']) ?></div>
                        <div class="text-muted"><?= e($rq['hospital_name']) ?> &bull; <?= e($rq['request_code']) ?></div>
                    </td>
                    <td><?= blood_group_badge($rq['blood_group']) ?> <span class="ms-1 fw-semibold"><?= e($rq['component_name']) ?></span> (<?= (int)$rq['units_fulfilled'] ?>/<?= (int)$rq['units_requested'] ?>)</td>
                    <td><?= priority_badge($rq['priority']) ?></td>
                    <td><?= status_badge($rq['status']) ?></td>
                    <td>
                        <a href="<?= e(url('pages/requests.php?view=' . $rq['id'])) ?>" class="btn btn-sm btn-outline-primary">Open</a>
                        <?php if (in_array($rq['status'], ['Approved','Partially Fulfilled'], true) && has_perm('issues.issue')): ?>
                        <a href="<?= e(url('pages/issues.php?request_id=' . $rq['id'])) ?>" class="btn btn-sm btn-blood">Give Blood</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php else: ?>
<!-- FULL ERP & LABORATORY ANALYTICS DASHBOARD -->
<?php
$trendRows = db_fetch_all(
    "SELECT donation_date, COUNT(*) AS cnt FROM donations WHERE is_deleted = 0 AND status = 'Collected' AND donation_date >= DATE_SUB(CURDATE(), INTERVAL 13 DAY) GROUP BY donation_date ORDER BY donation_date ASC"
);
$trendMap = array_column($trendRows, 'cnt', 'donation_date');
$trendLabels = [];
$trendValues = [];
for ($i = 13; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-{$i} days"));
    $trendLabels[] = date('d M', strtotime($d));
    $trendValues[] = (int)($trendMap[$d] ?? 0);
}
$compDist = db_fetch_all(
    "SELECT bc.name, COUNT(bu.id) AS cnt FROM blood_components bc LEFT JOIN blood_units bu ON bu.component_id = bc.id AND bu.is_deleted = 0 AND bu.inventory_status = 'Available' AND bu.expiry_date >= CURDATE() WHERE bc.is_deleted = 0 AND bc.is_active = 1 GROUP BY bc.id, bc.name ORDER BY bc.id ASC"
);
?>
<div class="row g-3 mb-3">
    <div class="col-6 col-md-4 col-xl-2"><div class="bbms-stat-card"><div class="text-muted small">Available Units</div><div class="fs-3 fw-bold text-success"><?= (int)($invSummary['total_available'] ?? 0) ?></div><div class="small text-muted">WB: <?= (int)($invSummary['wb_units'] ?? 0) ?> &bull; RBC: <?= (int)($invSummary['prbc_units'] ?? 0) ?></div></div></div>
    <div class="col-6 col-md-4 col-xl-2"><div class="bbms-stat-card"><div class="text-muted small">Components Avail.</div><div class="fs-3 fw-bold text-primary"><?= (int)($invSummary['plt_units'] ?? 0) + (int)($invSummary['plasma_units'] ?? 0) + (int)($invSummary['cryo_units'] ?? 0) ?></div><div class="small text-muted">PLT: <?= (int)($invSummary['plt_units'] ?? 0) ?> &bull; PLS: <?= (int)($invSummary['plasma_units'] ?? 0) ?> &bull; CRY: <?= (int)($invSummary['cryo_units'] ?? 0) ?></div></div></div>
    <div class="col-6 col-md-4 col-xl-2"><div class="bbms-stat-card"><div class="text-muted small">Reserved / Quarantine</div><div class="fs-3 fw-bold text-info"><?= (int)($invSummary['reserved_units'] ?? 0) ?> <span class="fs-6 text-warning">/ <?= (int)($invSummary['quarantined_units'] ?? 0) ?></span></div><div class="small text-muted">Allocated vs On Hold</div></div></div>
    <div class="col-6 col-md-4 col-xl-2"><div class="bbms-stat-card"><div class="text-muted small">Expiring (<?= $expUrgentDays ?>d / <?= $expPrimaryDays ?>d)</div><div class="fs-3 fw-bold text-warning"><?= (int)($invSummary['exp_7_days'] ?? 0) ?> <span class="fs-6 text-muted">/ <?= (int)($invSummary['exp_30_days'] ?? 0) ?></span></div><div class="small text-danger">Expired: <?= (int)($invSummary['expired_units'] ?? 0) ?> &bull; Wastage: <?= $wastageTotal ?></div></div></div>
    <div class="col-6 col-md-4 col-xl-2"><div class="bbms-stat-card"><div class="text-muted small">Donations (Today/Mo)</div><div class="fs-3 fw-bold"><?= (int)($donStats['donations_today'] ?? 0) ?> <span class="fs-6 text-muted">/ <?= (int)($donStats['donations_month'] ?? 0) ?></span></div><div class="small text-muted">Donors: <?= (int)($donorStats['active_donors'] ?? 0) ?> Active / <?= (int)($donorStats['deferred_donors'] ?? 0) ?> Def</div></div></div>
    <div class="col-6 col-md-4 col-xl-2"><div class="bbms-stat-card"><div class="text-muted small">Requests &amp; Issued</div><div class="fs-3 fw-bold text-danger"><?= (int)($reqStats['pending_requests'] ?? 0) ?> <span class="fs-6 text-muted">pend</span></div><div class="small text-muted">Emerg: <?= (int)($reqStats['emergency_requests'] ?? 0) ?> &bull; Iss Today: <?= (int)($issueStats['issued_today'] ?? 0) ?> (Mo: <?= (int)($issueStats['issued_month'] ?? 0) ?>)</div></div></div>
</div>

<div class="bbms-card mb-3">
    <div class="bbms-card-header"><span><i class="bi bi-grid-3x3-gap text-danger me-2"></i>Blood Group Availability Grid</span><span class="small text-muted fw-normal">Configurable in Settings</span></div>
    <div class="p-3"><div class="row g-2">
        <?php foreach ($bgLookups as $bgItem):
            $bgCode = $bgItem['item_code'];
            $avail = (int)($bgMap[$bgCode]['available_qty'] ?? 0);
            $resv = (int)($bgMap[$bgCode]['reserved_qty'] ?? 0);
            $expSoon = (int)($bgMap[$bgCode]['expiring_soon'] ?? 0);
            $lowThresh = (int)($bgItem['meta']['low_threshold'] ?? setting('low_stock_default_threshold', 5));
            $critThresh = (int)($bgItem['meta']['critical_threshold'] ?? setting('critical_stock_default_threshold', 2));
            $levelClass = $avail <= $critThresh ? 'level-critical' : ($avail <= $lowThresh ? 'level-low' : '');
            $levelBadge = $avail <= $critThresh ? '<span class="badge bg-danger">Critical</span>' : ($avail <= $lowThresh ? '<span class="badge bg-warning text-dark">Low Stock</span>' : '<span class="badge bg-success-subtle text-success">Adequate</span>');
            $barPct = min(100, $lowThresh > 0 ? (int)round(($avail / ($lowThresh * 2)) * 100) : 100);
            $barColor = $avail <= $critThresh ? 'bg-danger' : ($avail <= $lowThresh ? 'bg-warning' : 'bg-success');
        ?>
        <div class="col-6 col-md-3"><div class="bbms-blood-tile <?= $levelClass ?>">
            <div class="d-flex justify-content-between align-items-center mb-2"><span class="fs-5 fw-bold text-danger"><?= e(format_blood_group($bgCode)) ?></span><?= $levelBadge ?></div>
            <div class="d-flex justify-content-between small mb-1"><span>Available: <strong class="fs-6"><?= $avail ?></strong></span><span class="text-muted">Reserved: <strong><?= $resv ?></strong></span></div>
            <div class="progress mb-2" style="height: 6px;"><div class="progress-bar <?= $barColor ?>" style="width: <?= max(5, $barPct) ?>%"></div></div>
            <div class="d-flex justify-content-between" style="font-size:0.75rem;"><span class="text-muted">Min: <?= $lowThresh ?></span><span class="<?= $expSoon > 0 ? 'text-warning fw-semibold' : 'text-muted' ?>">Exp <?= $expUrgentDays ?>d: <?= $expSoon ?></span></div>
        </div></div>
        <?php endforeach; ?>
    </div></div>
</div>

<div class="row g-3">
    <div class="col-lg-7"><div class="bbms-card h-100"><div class="bbms-card-header"><span><i class="bi bi-graph-up text-primary me-2"></i>14-Day Collection Trend</span></div><div class="p-3"><canvas id="collectionTrendChart" height="125"></canvas></div></div></div>
    <div class="col-lg-5"><div class="bbms-card h-100"><div class="bbms-card-header"><span><i class="bi bi-pie-chart text-danger me-2"></i>Available Stock by Component</span></div><div class="p-3"><canvas id="componentDistChart" height="160"></canvas></div></div></div>
</div>

<?php
$compLabelsJson = json_encode(array_column($compDist, 'name'));
$compCountsJson = json_encode(array_map('intval', array_column($compDist, 'cnt')));
$trendLabelsJson = json_encode($trendLabels);
$trendValuesJson = json_encode($trendValues);
$extra_scripts = '<script src="' . e(url('assets/vendor/chart.umd.min.js')) . '"></script>
<script>document.addEventListener("DOMContentLoaded",function(){const t=document.getElementById("collectionTrendChart");if(t&&window.Chart){new Chart(t,{type:"line",data:{labels:' . $trendLabelsJson . ',datasets:[{label:"Units Collected",data:' . $trendValuesJson . ',borderColor:"#c81e2b",backgroundColor:"rgba(200,30,43,0.12)",fill:true,tension:0.3}]},options:{responsive:true,plugins:{legend:{display:false}},scales:{y:{beginAtZero:true,ticks:{precision:0}}}}});}const c=document.getElementById("componentDistChart");if(c&&window.Chart){new Chart(c,{type:"doughnut",data:{labels:' . $compLabelsJson . ',datasets:[{data:' . $compCountsJson . ',backgroundColor:["#c81e2b","#0f1e36","#2563eb","#059669","#d97706","#7c3aed"]}]},options:{responsive:true,plugins:{legend:{position:"bottom"}}}});}});</script>';
?>
<?php endif; ?>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
