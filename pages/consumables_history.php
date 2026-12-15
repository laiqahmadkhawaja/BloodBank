<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('inventory.view');

bbms_consumables_ensure();

$allItems = db_fetch_all("SELECT id, item_name, category, unit_label FROM consumable_items ORDER BY item_name ASC");

$fromInput = trim((string)($_GET['from'] ?? ''));
$toInput = trim((string)($_GET['to'] ?? ''));
$fromDate = $fromInput !== '' ? (bbms_parse_date($fromInput) ?? '') : '';
$toDate = $toInput !== '' ? (bbms_parse_date($toInput) ?? '') : '';
$itemFilter = max(0, (int)($_GET['item_id'] ?? 0));
$typeFilter = trim((string)($_GET['type'] ?? ''));
if (!in_array($typeFilter, ['', 'in', 'out'], true)) {
    $typeFilter = '';
}
$qFilter = trim((string)($_GET['q'] ?? ''));

$where = ["1=1"];
$params = [];
if ($fromDate !== '') {
    $where[] = "DATE(cm.created_at) >= ?";
    $params[] = $fromDate;
}
if ($toDate !== '') {
    $where[] = "DATE(cm.created_at) <= ?";
    $params[] = $toDate;
}
if ($itemFilter > 0) {
    $where[] = "cm.consumable_id = ?";
    $params[] = $itemFilter;
}
if ($typeFilter === 'in') {
    $where[] = "cm.qty_change > 0";
} elseif ($typeFilter === 'out') {
    $where[] = "cm.qty_change < 0";
}
if ($qFilter !== '') {
    $like = '%' . $qFilter . '%';
    $where[] = "(ci.item_name LIKE ? OR COALESCE(cm.notes, '') LIKE ? OR COALESCE(u.full_name, '') LIKE ?)";
    array_push($params, $like, $like, $like);
}
$whereSql = implode(' AND ', $where);

$movements = db_fetch_all(
    "SELECT cm.*, ci.item_name, ci.category, ci.unit_label, COALESCE(u.full_name, 'System') AS actor_name
     FROM consumable_movements cm
     INNER JOIN consumable_items ci ON ci.id = cm.consumable_id
     LEFT JOIN users u ON u.id = cm.user_id
     WHERE {$whereSql}
     ORDER BY cm.id DESC
     LIMIT 500",
    $params
);

$totalAdded = 0;
$totalUsed = 0;
foreach ($movements as $mv) {
    $chg = (int)$mv['qty_change'];
    if ($chg >= 0) {
        $totalAdded += $chg;
    } else {
        $totalUsed += abs($chg);
    }
}

$page_title = 'Consumables History Chart (' . count($movements) . ' Record' . (count($movements) === 1 ? '' : 's') . ')';
$page_subtitle = 'کنزیومیبل آئٹمز ہسٹری چارٹ — Complete date-wise filterable log of CPD bags, kits added, and kits used';
$breadcrumbs = [
    ['label' => 'Daily Stock Report', 'url' => url('pages/daily_report.php')],
    ['label' => 'Consumable Items', 'url' => url('pages/consumables.php')],
    ['label' => 'History Chart'],
];
$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<a href="' . e(url('pages/daily_report.php')) . '" class="btn btn-sm btn-outline-success fw-semibold" id="btnHistBackDaily"><i class="bi bi-clipboard2-data me-1"></i>Back to Daily Sheet</a>'
    . '<a href="' . e(url('pages/consumables.php')) . '" class="btn btn-sm btn-outline-secondary" id="btnHistBackCons"><i class="bi bi-arrow-left me-1"></i>Back to Consumables</a>'
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark fw-semibold"><i class="bi bi-printer me-1"></i>Print History Chart</button>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>
<style>
@page { size: A4 portrait; margin: 8mm; }
@media print {
    html, body { font-size: 10px !important; background: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .bbms-shell, .bbms-main, .bbms-content { display: block !important; min-height: 0 !important; margin: 0 !important; padding: 0 !important; animation: none !important; opacity: 1 !important; transform: none !important; }
    .bbms-card { border: 1px solid #cbd5e1 !important; box-shadow: none !important; }
    #consHistoryTable th, #consHistoryTable td { padding: 3px 5px !important; font-size: 9.5px !important; }
}
</style>

<!-- Print Header -->
<div class="d-none d-print-block mb-2 pb-2 border-bottom">
    <div class="d-flex justify-content-between align-items-end">
        <div>
            <h5 class="mb-0 fw-bold"><?= e(setting('report_center_title', setting('blood_bank_name', 'PRBC Blood Bank'))) ?></h5>
            <div class="small">Consumables History Chart &bull; Entries: <strong><?= count($movements) ?></strong> &bull; Added: <strong>+<?= $totalAdded ?></strong> &bull; Used: <strong>-<?= $totalUsed ?></strong></div>
        </div>
        <div class="small text-end">Printed: <strong><?= e(date('d/m/Y h:i A')) ?></strong></div>
    </div>
</div>

<!-- Date & Item Filter Card -->
<div class="bbms-card p-3 mb-3 bbms-no-print">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
        <span class="small fw-bold text-primary"><i class="bi bi-funnel me-1"></i>Filter Consumables History (تاریخ و آئٹم کے مطابق تلاش)</span>
        <div class="d-flex gap-1 flex-wrap">
            <a href="<?= e(url('pages/consumables_history.php?from=' . urlencode(date('d/m/Y')) . '&to=' . urlencode(date('d/m/Y')))) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" style="font-size:0.75rem;">Today</a>
            <a href="<?= e(url('pages/consumables_history.php?from=' . urlencode(date('d/m/Y', strtotime('-6 days'))) . '&to=' . urlencode(date('d/m/Y')))) ?>" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.75rem;">Last 7 Days</a>
            <a href="<?= e(url('pages/consumables_history.php?from=' . urlencode(date('d/m/Y', strtotime('-29 days'))) . '&to=' . urlencode(date('d/m/Y')))) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:0.75rem;">Last 30 Days</a>
        </div>
    </div>
    <form method="get" class="row g-2 align-items-end">
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">From Date</label>
            <input type="text" name="from" data-pk-date="1" class="form-control form-control-sm" value="<?= e($fromDate !== '' ? date('d/m/Y', strtotime($fromDate)) : '') ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">To Date</label>
            <input type="text" name="to" data-pk-date="1" class="form-control form-control-sm" value="<?= e($toDate !== '' ? date('d/m/Y', strtotime($toDate)) : '') ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small fw-semibold mb-1">Consumable Item</label>
            <select name="item_id" class="form-select form-select-sm" data-no-search="1">
                <option value="0">All Items</option>
                <?php foreach ($allItems as $ai): ?>
                <option value="<?= (int)$ai['id'] ?>" <?= $itemFilter === (int)$ai['id'] ? 'selected' : '' ?>><?= e($ai['item_name']) ?> (<?= e($ai['category']) ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Movement Type</label>
            <select name="type" class="form-select form-select-sm" data-no-search="1">
                <option value="" <?= $typeFilter === '' ? 'selected' : '' ?>>All (+In / -Out)</option>
                <option value="in" <?= $typeFilter === 'in' ? 'selected' : '' ?>>Added (+In)</option>
                <option value="out" <?= $typeFilter === 'out' ? 'selected' : '' ?>>Used (-Out)</option>
            </select>
        </div>
        <div class="col-12 col-md-3 d-flex gap-1 align-items-end">
            <div class="flex-fill">
                <label class="form-label small fw-semibold mb-1">Notes / Staff</label>
                <input type="text" name="q" class="form-control form-control-sm" value="<?= e($qFilter) ?>" placeholder="Search note or staff...">
            </div>
            <button type="submit" class="btn btn-sm btn-primary fw-semibold"><i class="bi bi-search"></i> Search</button>
            <a href="<?= e(url('pages/consumables_history.php')) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
        </div>
    </form>
</div>

<!-- Summary Strip -->
<div class="row g-2 mb-3">
    <div class="col-4">
        <div class="bbms-stat-card p-2 px-3">
            <div class="small text-muted">Total Entries</div>
            <div class="fs-5 fw-bold text-dark"><?= count($movements) ?></div>
        </div>
    </div>
    <div class="col-4">
        <div class="bbms-stat-card p-2 px-3 border-success-subtle">
            <div class="small text-muted">Total Added (+In)</div>
            <div class="fs-5 fw-bold text-success">+<?= $totalAdded ?></div>
        </div>
    </div>
    <div class="col-4">
        <div class="bbms-stat-card p-2 px-3 border-danger-subtle">
            <div class="small text-muted">Total Used (-Out)</div>
            <div class="fs-5 fw-bold text-danger">-<?= $totalUsed ?></div>
        </div>
    </div>
</div>

<!-- Complete History Chart Table -->
<div class="bbms-card">
    <div class="bbms-card-header py-2 px-3">
        <span class="fw-bold"><i class="bi bi-table text-primary me-2"></i>Consumables Usage &amp; Stock Chart</span>
        <span class="badge bg-dark"><?= count($movements) ?> <?= count($movements) === 1 ? 'Entry' : 'Entries' ?></span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered table-hover align-middle mb-0 small" id="consHistoryTable">
            <thead class="table-light">
                <tr>
                    <th style="width:36px;">#</th>
                    <th>Date &amp; Time</th>
                    <th>Item Name</th>
                    <th>Category</th>
                    <th>Type</th>
                    <th class="text-end">Qty Change</th>
                    <th class="text-end">Balance After</th>
                    <th>Notes / Patient / Issue</th>
                    <th>Operator</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($movements as $idx => $mv):
                    $chg = (int)$mv['qty_change'];
                    $isIn = $chg >= 0;
                ?>
                <tr>
                    <td class="text-muted"><?= $idx + 1 ?></td>
                    <td class="text-nowrap"><?= e(format_datetime($mv['created_at'])) ?></td>
                    <td class="fw-semibold"><?= e($mv['item_name']) ?></td>
                    <td><span class="badge bg-light text-dark border"><?= e($mv['category']) ?></span></td>
                    <td>
                        <?php if ($isIn): ?>
                        <span class="badge bg-success-subtle text-success border border-success-subtle">Added (+In)</span>
                        <?php else: ?>
                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle">Used (-Out)</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end fw-bold <?= $isIn ? 'text-success' : 'text-danger' ?>">
                        <?= $isIn ? '+' . $chg : $chg ?> <span class="text-muted fw-normal"><?= e($mv['unit_label']) ?></span>
                    </td>
                    <td class="text-end fw-semibold"><?= (int)$mv['qty_after'] ?> <span class="text-muted fw-normal"><?= e($mv['unit_label']) ?></span></td>
                    <td class="text-muted"><?= e($mv['notes'] ?: '—') ?></td>
                    <td><?= e($mv['actor_name']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($movements)): ?>
                <tr><td colspan="9" class="text-center text-muted py-4">No consumable movements match these filters.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
