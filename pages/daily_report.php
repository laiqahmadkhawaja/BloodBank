<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_any_perm(['reports.view', 'dashboard.view']);

bbms_simple_defaults_ensure();
bbms_daily_report_ensure();

$uid = (int)current_user()['id'];
$currentUserName = (string)(current_user()['full_name'] ?? 'Counter Staff');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $postAction = $_POST['action'] ?? '';
    $redirDate = bbms_parse_date((string)($_POST['redirect_date'] ?? ''), date('Y-m-d')) ?: date('Y-m-d');

    if ($postAction === 'start_shift') {
        try {
            $openingCash = max(0.0, (float)($_POST['opening_cash'] ?? 0));
            $notes = trim((string)($_POST['shift_notes'] ?? ''));
            $shiftId = bbms_start_daily_shift($uid, $currentUserName, $openingCash, $notes);
            set_flash('success', 'New duty shift started with Opening Cash ' . format_money($openingCash) . ' and current blood stock snapshot.');
            redirect('pages/daily_report.php?date=' . urlencode(date('Y-m-d')) . '&scope=shift&shift_id=' . $shiftId);
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/daily_report.php?date=' . urlencode($redirDate));
        }
    } elseif ($postAction === 'close_shift') {
        try {
            $shiftId = (int)($_POST['shift_id'] ?? 0);
            $handoverTo = trim((string)($_POST['handover_to'] ?? ''));
            $notes = trim((string)($_POST['handover_notes'] ?? ''));
            $closed = bbms_close_daily_shift($shiftId, $uid, $handoverTo, $notes);
            set_flash('success', "Shift {$closed['shift_code']} closed & handed over. Closing Cash in Hand: " . format_money($closed['closing_cash']) . '.');
            redirect('pages/daily_report.php?date=' . urlencode($closed['shift_date']) . '&scope=shift&shift_id=' . $shiftId);
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/daily_report.php?date=' . urlencode($redirDate));
        }
    } elseif ($postAction === 'cancel_return_issue') {
        require_any_perm(['issues.issue', 'returns.create', 'inventory.create', 'finance.create']);
        $redirScope = trim((string)($_POST['redirect_scope'] ?? ''));
        $redirShiftId = (int)($_POST['redirect_shift_id'] ?? 0);
        try {
            $res = bbms_cancel_or_return_issue((int)($_POST['issue_id'] ?? 0), 'Returned / Cancelled from Daily Report', $uid);
            set_flash('success', bbms_format_return_issue_flash($res));
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        $qs = 'date=' . urlencode($redirDate);
        if ($redirScope === 'shift' && $redirShiftId > 0) {
            $qs .= '&scope=shift&shift_id=' . $redirShiftId;
        }
        redirect('pages/daily_report.php?' . $qs);
    }
}

$reportDate = bbms_parse_date((string)($_GET['date'] ?? ''), date('Y-m-d')) ?: date('Y-m-d');
$staffFilter = (int)($_GET['staff_id'] ?? 0);
$scope = trim((string)($_GET['scope'] ?? ''));
$requestedShiftId = (int)($_GET['shift_id'] ?? 0);

$openShift = bbms_get_open_shift();
$selectedShift = null;
if ($requestedShiftId > 0) {
    $selectedShift = db_fetch_one("SELECT * FROM daily_shift_handovers WHERE id = ?", [$requestedShiftId], 'i') ?: null;
} elseif ($scope === 'shift' && $openShift) {
    $selectedShift = $openShift;
}

if ($scope === '' && $reportDate === date('Y-m-d') && $openShift) {
    // Keep full day default unless explicitly switched to shift, so user sees everything on that date at a glance
    $scope = 'day';
}

$useShiftMode = ($scope === 'shift' && $selectedShift !== null);
$sinceDt = $useShiftMode ? $selectedShift['started_at'] : null;
$untilDt = $useShiftMode ? ($selectedShift['ended_at'] ?: null) : null;
$openingCash = $useShiftMode ? (float)$selectedShift['opening_cash'] : 0.0;

$summary = bbms_get_daily_working_summary(
    $reportDate,
    $staffFilter > 0 ? $staffFilter : null,
    $sinceDt,
    $untilDt,
    $openingCash
);
$totals = $summary['totals'];
$stockNow = bbms_get_current_stock_snapshot();
$openingStockSnap = ($useShiftMode && !empty($selectedShift['opening_stock_json']))
    ? (json_decode((string)$selectedShift['opening_stock_json'], true) ?: null)
    : null;
$closingStockSnap = ($useShiftMode && !empty($selectedShift['closing_stock_json']))
    ? (json_decode((string)$selectedShift['closing_stock_json'], true) ?: null)
    : null;
$effectiveEndStock = $closingStockSnap ?: $stockNow;

// Overall open receivable / payable context (so counter staff knows all-time market udhar alongside today's movement)
$allOpenReceivable = (float)db_fetch_val("SELECT COALESCE(SUM(balance_amount), 0) FROM invoices WHERE is_deleted = 0 AND status IN ('Unpaid','Partially Paid') AND balance_amount > 0");
$allOpenPayable = (float)db_fetch_val("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE is_deleted = 0 AND payment_method LIKE '%Due%' AND status != 'Voided'");

$staffUsers = db_fetch_all("SELECT id, full_name FROM users WHERE is_deleted = 0 AND status = 'active' ORDER BY full_name ASC");
$shiftHistory = db_fetch_all("SELECT * FROM daily_shift_handovers ORDER BY id DESC LIMIT 12");

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $csvRows = [];
    foreach ($summary['stock_out_rows'] as $so) {
        $csvRows[] = [
            'Stock Out',
            format_datetime($so['issue_datetime']),
            $so['voucher_number'],
            $so['patient_name'] . ' (' . $so['hospital_name'] . ')',
            bbms_format_bags_list($so['bags_list'] ?? ''),
            (int)$so['bag_qty'],
            number_format((float)$so['total_amount'], 2, '.', ''),
            number_format((float)$so['paid_amount'], 2, '.', ''),
            number_format((float)$so['balance_amount'], 2, '.', ''),
            $so['staff_name'],
        ];
    }
    foreach ($summary['stock_in_rows'] as $si) {
        $dispBag = bbms_display_bag_no($si['barcode']);
        $bg = $si['confirmed_blood_group'] ?: $si['initial_blood_group'];
        $csvRows[] = [
            'Stock In (' . ($si['donor_type'] === 'External Purchase' ? 'Purchase' : 'Donor/Sep') . ')',
            format_datetime($si['collection_datetime']),
            $dispBag !== '' ? $dispBag : '-',
            $si['source_name'],
            format_blood_group($bg) . ' ' . $si['comp_short'],
            1,
            '0.00',
            '0.00',
            '0.00',
            $si['staff_name'],
        ];
    }
    stream_csv(
        'daily_stock_report_' . $reportDate . '.csv',
        ['Type', 'Date/Time', 'Voucher / Bag #', 'Patient / Supplier', 'Blood / Comp', 'Qty', 'Total', 'Paid', 'Due', 'Staff'],
        $csvRows
    );
}

$page_title = 'Daily Stock & Shift Handover Report';
$page_subtitle = 'روزانہ کی مکمل ورکنگ، کیش اور اسٹاک ہینڈ اوور — Track daily Stock In, Stock Out, Cash, Bank, Payables & Handover';
$breadcrumbs = [['label' => 'Daily Stock Report']];
$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<a href="' . e(url('pages/simple_reports.php?tab=due')) . '" class="btn btn-sm btn-outline-primary"><i class="bi bi-exclamation-circle me-1"></i>Due &amp; Sales Reports</a>'
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark"><i class="bi bi-printer me-1"></i>Print Report</button>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>

<!-- Filter & Date / Scope Toolbar -->
<div class="bbms-card p-3 mb-3 bbms-no-print">
    <form method="get" class="row g-2 align-items-end">
        <div class="col-6 col-md-3">
            <label class="form-label small fw-semibold mb-1">Report Date (DD/MM/YYYY)</label>
            <input type="text" name="date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y', strtotime($reportDate))) ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small fw-semibold mb-1">On-Duty Staff</label>
            <select name="staff_id" class="form-select form-select-sm" data-no-search="1">
                <option value="0">All Staff Combined</option>
                <?php foreach ($staffUsers as $su): ?>
                <option value="<?= (int)$su['id'] ?>" <?= $staffFilter === (int)$su['id'] ? 'selected' : '' ?>><?= e($su['full_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-md-6 d-flex gap-2 flex-wrap">
            <button type="submit" class="btn btn-sm btn-blood"><i class="bi bi-funnel me-1"></i>Show Date Report</button>
            <a href="<?= e(url('pages/daily_report.php?date=' . urlencode(date('Y-m-d')))) ?>" class="btn btn-sm btn-outline-secondary">Today</a>
            <?php if ($openShift): ?>
            <a href="<?= e(url('pages/daily_report.php?date=' . urlencode($openShift['shift_date']) . '&scope=shift&shift_id=' . (int)$openShift['id'])) ?>" class="btn btn-sm <?= $useShiftMode && (int)$selectedShift['id'] === (int)$openShift['id'] ? 'btn-primary' : 'btn-outline-primary' ?>">
                <i class="bi bi-clock-history me-1"></i>Active Shift Only
            </a>
            <?php endif; ?>
            <a href="<?= e(url('pages/daily_report.php?date=' . urlencode($reportDate) . ($staffFilter > 0 ? '&staff_id=' . $staffFilter : '') . ($useShiftMode ? '&scope=shift&shift_id=' . (int)$selectedShift['id'] : '') . '&export=csv')) ?>" class="btn btn-sm btn-outline-success">
                <i class="bi bi-file-earmark-spreadsheet me-1"></i>CSV
            </a>
        </div>
    </form>
</div>

<!-- Duty Shift / Zero-Cash Handover Control Card -->
<div class="bbms-card p-3 mb-3 border <?= $openShift ? 'border-primary' : 'border-secondary-subtle' ?>">
    <?php if ($openShift): ?>
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
        <div>
            <span class="badge bg-primary me-1">ACTIVE SHIFT</span>
            <strong><?= e($openShift['shift_code']) ?></strong> &bull; On Duty: <strong><?= e($openShift['staff_name']) ?></strong>
            <div class="small text-muted mt-1">
                Started: <?= e(format_datetime($openShift['started_at'])) ?> &bull;
                Opening Cash: <strong><?= format_money($openShift['opening_cash']) ?></strong>
                <?php if (!$useShiftMode): ?>
                &bull; <a href="<?= e(url('pages/daily_report.php?date=' . urlencode($openShift['shift_date']) . '&scope=shift&shift_id=' . (int)$openShift['id'])) ?>" class="fw-semibold text-decoration-none">Switch to Active Shift View &rarr;</a>
                <?php endif; ?>
            </div>
        </div>
        <form method="post" class="d-flex gap-2 flex-wrap align-items-center bbms-no-print" onsubmit="return confirm('Close this shift and save handover snapshot?');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="close_shift">
            <input type="hidden" name="shift_id" value="<?= (int)$openShift['id'] ?>">
            <input type="hidden" name="redirect_date" value="<?= e($reportDate) ?>">
            <input type="text" name="handover_to" class="form-control form-control-sm" style="width:160px;" placeholder="Handover To (Name)">
            <input type="text" name="handover_notes" class="form-control form-control-sm" style="width:170px;" placeholder="Shift note (optional)">
            <button type="submit" class="btn btn-sm btn-dark"><i class="bi bi-box-arrow-right me-1"></i>Close &amp; Handover Shift</button>
        </form>
    </div>
    <?php else: ?>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <div class="fw-bold text-dark"><i class="bi bi-sunrise text-warning me-2"></i>Start Duty Shift (Zero Cash &amp; Opening Stock Snapshot)</div>
            <div class="small text-muted">صبح ڈیوٹی شروع کرتے وقت کلک کریں — Starts your shift counter at <strong>Rs. 0.00 Cash</strong> and saves current Available Stock for end-of-shift handover.</div>
        </div>
        <form method="post" class="d-flex gap-2 align-items-center flex-wrap bbms-no-print">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="start_shift">
            <input type="hidden" name="redirect_date" value="<?= e($reportDate) ?>">
            <div class="input-group input-group-sm" style="width:180px;">
                <span class="input-group-text">Opening Cash</span>
                <input type="number" step="0.01" min="0" name="opening_cash" class="form-control" value="0">
            </div>
            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-play-circle me-1"></i>Start Shift (0 Cash)</button>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($useShiftMode && $selectedShift): ?>
    <div class="alert alert-info py-2 px-3 mt-2 mb-0 small d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <strong>Viewing Shift Window:</strong> <?= e($selectedShift['shift_code']) ?> (<?= e(format_datetime($selectedShift['started_at'])) ?> &rarr; <?= $selectedShift['ended_at'] ? e(format_datetime($selectedShift['ended_at'])) : 'Now' ?>)
            <?php if ($selectedShift['status'] === 'Closed' && $selectedShift['handover_to']): ?>
                &bull; Handed over to: <strong><?= e($selectedShift['handover_to']) ?></strong>
            <?php endif; ?>
        </div>
        <a href="<?= e(url('pages/daily_report.php?date=' . urlencode($reportDate))) ?>" class="btn btn-sm btn-outline-dark py-0 px-2 bbms-no-print">Show Full Date</a>
    </div>
    <?php endif; ?>
</div>

<!-- Print Header Summary -->
<div class="d-none d-print-block mb-3 border-bottom pb-2">
    <h5 class="mb-0 fw-bold"><?= e(setting('report_center_title', setting('blood_bank_name', 'PRBC Blood Bank'))) ?> — Daily Stock &amp; Shift Handover Report</h5>
    <div class="small text-muted">
        Report Date: <strong><?= e(format_date($reportDate)) ?></strong> &bull;
        Scope: <strong><?= $useShiftMode ? ('Shift ' . e($selectedShift['shift_code']) . ' (' . e($selectedShift['staff_name']) . ')') : 'Full Day' ?></strong> &bull;
        Printed: <?= e(date('d/m/Y h:i A')) ?>
    </div>
</div>

<!-- 4 Primary Financial & Operational Handover KPI Cards -->
<div class="row g-2 mb-3">
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card h-100 border-start border-4 border-success">
            <div class="small text-muted fw-semibold">Cash in Hand (Handover)</div>
            <div class="fs-4 fw-bold text-success"><?= format_money($totals['net_cash_hand']) ?></div>
            <div class="text-muted" style="font-size:0.74rem;">
                Opening: <?= format_money($totals['opening_cash']) ?> + Cash In: <?= format_money($totals['cash_in']) ?> &minus; Cash Out: <?= format_money($totals['cash_out'] + $totals['cash_refund']) ?>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card h-100 border-start border-4 border-primary">
            <div class="small text-muted fw-semibold">Collections (Cash + Bank)</div>
            <div class="fs-4 fw-bold text-primary"><?= format_money($totals['cash_in'] + $totals['bank_in']) ?></div>
            <div class="text-muted" style="font-size:0.74rem;">
                Cash: <strong><?= format_money($totals['cash_in']) ?></strong> &bull; Bank/Online: <strong><?= format_money($totals['bank_in']) ?></strong>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card h-100 border-start border-4 border-warning">
            <div class="small text-muted fw-semibold">Receivable Due (Udhar)</div>
            <div class="fs-4 fw-bold text-warning"><?= format_money($totals['receivable_due']) ?></div>
            <div class="text-muted" style="font-size:0.74rem;">
                <?= $useShiftMode ? 'This Shift' : 'Selected Date' ?> &bull; All Open: <a href="<?= e(url('pages/simple_reports.php?tab=due')) ?>" class="text-decoration-none"><?= format_money($allOpenReceivable) ?></a>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card h-100 border-start border-4 border-danger">
            <div class="small text-muted fw-semibold">Payments Out &amp; Payables</div>
            <div class="fs-4 fw-bold text-danger"><?= format_money($totals['cash_out'] + $totals['bank_out'] + $totals['payable_due']) ?></div>
            <div class="text-muted" style="font-size:0.74rem;">
                Paid Cash/Bank: <?= format_money($totals['cash_out'] + $totals['bank_out']) ?> &bull; Payable Due: <strong><?= format_money($totals['payable_due']) ?></strong> (All: <?= format_money($allOpenPayable) ?>)
            </div>
        </div>
    </div>
</div>

<!-- Stock In / Stock Out / Handover Stock Snapshot Matrix -->
<div class="bbms-card mb-3">
    <div class="bbms-card-header">
        <span><i class="bi bi-droplet-half text-danger me-2"></i>Stock Movement &amp; Current Handover Balance (اسٹاک کی مکمل تفصیل)</span>
        <div class="small text-muted fw-normal">
            Ready Now: <strong class="text-success"><?= (int)$effectiveEndStock['total_ready'] ?></strong> &bull;
            In: <strong class="text-primary"><?= (int)$totals['bags_in'] ?></strong> &bull;
            Out: <strong class="text-danger"><?= (int)$totals['bags_out'] ?></strong> &bull;
            Pending Approval: <strong class="text-warning"><?= (int)$effectiveEndStock['pending'] ?></strong>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered align-middle mb-0 small text-center" id="drStockMatrix">
            <thead class="table-light">
                <tr>
                    <th class="text-start">Blood Group / Type</th>
                    <th class="text-success">Ready Stock (Now)</th>
                    <th class="text-primary">Stock In (+)</th>
                    <th class="text-danger">Stock Out (-)</th>
                    <?php if ($openingStockSnap !== null): ?><th>Opening Stock</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach (get_blood_groups() as $bg):
                    $m = $summary['group_movement'][$bg] ?? ['in' => 0, 'out' => 0];
                    $openVal = $openingStockSnap ? (int)($openingStockSnap['groups'][$bg] ?? 0) : null;
                    $nowVal = (int)($effectiveEndStock['groups'][$bg] ?? 0);
                ?>
                <tr>
                    <td class="text-start fw-bold"><?= blood_group_badge($bg) ?></td>
                    <td class="fw-bold <?= $nowVal === 0 ? 'text-danger' : 'text-success' ?>"><?= $nowVal ?> Bag<?= $nowVal === 1 ? '' : 's' ?></td>
                    <td class="<?= $m['in'] > 0 ? 'text-primary fw-bold' : 'text-muted' ?>"><?= $m['in'] > 0 ? '+' . $m['in'] : '0' ?></td>
                    <td class="<?= $m['out'] > 0 ? 'text-danger fw-bold' : 'text-muted' ?>"><?= $m['out'] > 0 ? '-' . $m['out'] : '0' ?></td>
                    <?php if ($openingStockSnap !== null): ?><td><?= $openVal ?></td><?php endif; ?>
                </tr>
                <?php endforeach;
                $ffpM = $summary['group_movement']['FFP'] ?? ['in' => 0, 'out' => 0];
                $ffpOpen = $openingStockSnap ? (int)($openingStockSnap['ffp'] ?? 0) : null;
                $ffpNow = (int)($effectiveEndStock['ffp'] ?? 0);
                $sepM = $summary['group_movement']['SEPARATION_ONLY'] ?? ['in' => 0, 'out' => 0];
                $sepOpen = $openingStockSnap ? (int)($openingStockSnap['separation_only'] ?? 0) : null;
                $sepNow = (int)($effectiveEndStock['separation_only'] ?? 0);
                ?>
                <tr class="table-info">
                    <td class="text-start fw-bold"><span class="badge bg-info text-dark">FFP</span> Fresh Frozen Plasma</td>
                    <td class="fw-bold <?= $ffpNow === 0 ? 'text-danger' : 'text-success' ?>"><?= $ffpNow ?> Bag<?= $ffpNow === 1 ? '' : 's' ?></td>
                    <td class="<?= $ffpM['in'] > 0 ? 'text-primary fw-bold' : 'text-muted' ?>"><?= $ffpM['in'] > 0 ? '+' . $ffpM['in'] : '0' ?></td>
                    <td class="<?= $ffpM['out'] > 0 ? 'text-danger fw-bold' : 'text-muted' ?>"><?= $ffpM['out'] > 0 ? '-' . $ffpM['out'] : '0' ?></td>
                    <?php if ($openingStockSnap !== null): ?><td><?= $ffpOpen ?></td><?php endif; ?>
                </tr>
                <tr class="table-warning">
                    <td class="text-start fw-bold">
                        <span class="badge bg-danger">SEP</span>
                        <a href="<?= e(url('pages/separation_only.php')) ?>" class="text-dark text-decoration-none">Separation Only</a>
                    </td>
                    <td class="fw-bold <?= $sepNow === 0 ? 'text-muted' : 'text-success' ?>"><?= $sepNow ?> Bag<?= $sepNow === 1 ? '' : 's' ?></td>
                    <td class="<?= $sepM['in'] > 0 ? 'text-primary fw-bold' : 'text-muted' ?>"><?= $sepM['in'] > 0 ? '+' . $sepM['in'] : '0' ?></td>
                    <td class="<?= $sepM['out'] > 0 ? 'text-danger fw-bold' : 'text-muted' ?>"><?= $sepM['out'] > 0 ? '-' . $sepM['out'] : '0' ?></td>
                    <?php if ($openingStockSnap !== null): ?><td><?= $sepOpen ?></td><?php endif; ?>
                </tr>
            </tbody>
            <tfoot class="table-light fw-bold">
                <tr>
                    <td class="text-start">Total Active Stock</td>
                    <td class="text-success"><?= (int)$effectiveEndStock['total_ready'] ?> Bags Ready (Pending: <?= (int)$effectiveEndStock['pending'] ?>)</td>
                    <td class="text-primary">+<?= (int)$totals['bags_in'] ?></td>
                    <td class="text-danger">-<?= (int)$totals['bags_out'] ?></td>
                    <?php if ($openingStockSnap !== null): ?><td><?= (int)($openingStockSnap['total_ready'] ?? 0) ?></td><?php endif; ?>
                </tr>
            </tfoot>
        </table>
    </div>
</div>

<!-- Detailed Tables: Stock Out & Stock In -->
<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="bbms-card h-100">
            <div class="bbms-card-header">
                <span><i class="bi bi-box-arrow-up-right text-danger me-2"></i>Stock Out / Blood Issued (<?= (int)$totals['bags_out'] ?> Bags in <?= count($summary['stock_out_rows']) ?> Entries)</span>
                <a href="<?= e(url('pages/quick_issue.php')) ?>" class="btn btn-sm btn-outline-danger py-0 px-2 bbms-no-print">+ Patient Issue</a>
            </div>
            <div class="table-responsive bbms-scroll-table">
                <table class="table table-sm table-hover align-middle mb-0 small" id="drStockOutTable" data-sortable="1">
                    <thead class="table-light">
                        <tr><th>Time</th><th>Patient / Hospital</th><th>Bags</th><th class="text-end">Total</th><th class="text-end">Paid</th><th class="text-end">Due</th><th class="bbms-no-print" data-no-sort="1">Print</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($summary['stock_out_rows'] as $so): ?>
                        <tr>
                            <td data-sort-val="<?= (int)strtotime($so['issue_datetime']) ?>">
                                <div><?= e(date('h:i A', strtotime($so['issue_datetime']))) ?></div>
                                <small class="text-muted"><?= e($so['voucher_number']) ?></small>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= e($so['patient_name']) ?></div>
                                <small class="text-muted"><?= e($so['hospital_name']) ?><?= $so['sep_code'] ? ' &bull; ' . e($so['sep_code']) : '' ?></small>
                            </td>
                            <td>
                                <span class="badge bg-danger-subtle text-danger"><?= (int)$so['bag_qty'] ?></span>
                                <span class="text-muted"><?= e(bbms_format_bags_list($so['bags_list'] ?? '')) ?></span>
                            </td>
                            <td class="text-end fw-semibold"><?= format_money($so['total_amount']) ?></td>
                            <td class="text-end text-success"><?= format_money($so['paid_amount']) ?></td>
                            <td class="text-end <?= (float)$so['balance_amount'] > 0 ? 'text-danger fw-bold' : 'text-muted' ?>"><?= (float)$so['balance_amount'] > 0 ? format_money($so['balance_amount']) : '—' ?></td>
                            <td class="bbms-no-print">
                                <div class="d-flex gap-1">
                                    <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$so['issue_id'])) ?>" class="btn btn-sm btn-outline-dark py-0 px-1" title="Bill"><i class="bi bi-receipt"></i></a>
                                    <a href="<?= e(url('pages/issue_report.php?id=' . (int)$so['issue_id'])) ?>" class="btn btn-sm btn-outline-danger py-0 px-1" title="Report"><i class="bi bi-printer"></i></a>
                                    <?php if (has_any_perm(['issues.issue', 'returns.create', 'inventory.create', 'finance.create'])): ?>
                                    <?= bbms_render_return_issue_form(
                                        (int)$so['issue_id'],
                                        (string)($so['patient_name'] ?: $so['hospital_name']),
                                        '<input type="hidden" name="redirect_date" value="' . e($reportDate) . '">'
                                        . ($useShiftMode && $selectedShift ? '<input type="hidden" name="redirect_scope" value="shift"><input type="hidden" name="redirect_shift_id" value="' . (int)$selectedShift['id'] . '">' : ''),
                                        'btn btn-sm btn-outline-danger py-0 px-1',
                                        ''
                                    ) ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($summary['stock_out_rows'])): ?>
                        <tr><td colspan="7" class="text-center text-muted py-4">No blood issued or sold in this period.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="bbms-card h-100">
            <div class="bbms-card-header">
                <span><i class="bi bi-box-arrow-in-down text-primary me-2"></i>Stock In / Purchases &amp; Donations (<?= (int)$totals['bags_in'] ?> Bags)</span>
                <a href="<?= e(url('pages/stock_purchase.php')) ?>" class="btn btn-sm btn-outline-primary py-0 px-2 bbms-no-print">+ Stock In</a>
            </div>
            <div class="table-responsive bbms-scroll-table">
                <table class="table table-sm table-hover align-middle mb-0 small" id="drStockInTable" data-sortable="1">
                    <thead class="table-light">
                        <tr><th>Time</th><th>Bag #</th><th>Group / Comp</th><th>Source</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($summary['stock_in_rows'] as $si):
                            $dispBag = bbms_display_bag_no($si['barcode']);
                            $bg = $si['confirmed_blood_group'] ?: $si['initial_blood_group'];
                            $isPendingUnit = ($si['inventory_status'] === 'Testing Pending' && (int)$si['is_quarantined'] === 1);
                            $isSepUnit = (($si['donation_type'] ?? '') === 'Separation Only' || stripos((string)$si['notes'], 'Separation Only') !== false);
                            $srcType = $isSepUnit ? 'Separation' : ($si['donor_type'] === 'External Purchase' ? 'Purchase' : 'Donor');
                        ?>
                        <tr>
                            <td data-sort-val="<?= (int)strtotime($si['collection_datetime'] ?: $si['created_at']) ?>"><?= e(date('h:i A', strtotime($si['collection_datetime']))) ?></td>
                            <td><?= $dispBag !== '' ? '<code>' . e($dispBag) . '</code>' : '<span class="text-muted">—</span>' ?></td>
                            <td><?= blood_group_badge($bg) ?> <span class="badge bg-light text-dark border"><?= e($si['comp_short']) ?></span></td>
                            <td>
                                <div class="fw-semibold"><?= e($si['source_name']) ?></div>
                                <small class="text-muted"><?= e($srcType) ?> &bull; Exp: <?= e(format_date($si['expiry_date'])) ?></small>
                            </td>
                            <td><?= $isPendingUnit ? '<span class="badge bg-warning text-dark">Pending Stock</span>' : status_badge($si['inventory_status']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($summary['stock_in_rows'])): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No stock added or donated in this period.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Detailed Tables: Payments Collected & Payables / Expenses -->
<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="bbms-card h-100">
            <div class="bbms-card-header">
                <span><i class="bi bi-cash-coin text-success me-2"></i>Cash &amp; Bank Collected (<?= count($summary['payment_rows']) ?> Receipts)</span>
                <span class="badge bg-success"><?= format_money($totals['cash_in'] + $totals['bank_in']) ?></span>
            </div>
            <div class="table-responsive bbms-scroll-table">
                <table class="table table-sm table-hover align-middle mb-0 small" id="drPaymentsTable" data-sortable="1">
                    <thead class="table-light">
                        <tr><th>Receipt #</th><th>Party / Patient</th><th>Method</th><th class="text-end">Amount</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($summary['payment_rows'] as $py): ?>
                        <tr>
                            <td>
                                <code><?= e($py['receipt_number']) ?></code>
                                <div class="text-muted" style="font-size:0.72rem;"><?= e($py['invoice_number'] ?: '') ?> &bull; <?= e($py['staff_name']) ?></div>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= e($py['patient_name'] ?: ($py['hospital_name'] ?: 'Counter')) ?></div>
                                <small class="text-muted"><?= e($py['notes'] ?: $py['payment_type']) ?></small>
                            </td>
                            <td><span class="badge <?= strtolower(trim((string)$py['payment_method'])) === 'cash' ? 'bg-success-subtle text-success' : 'bg-primary-subtle text-primary' ?>"><?= e($py['payment_method']) ?></span></td>
                            <td class="text-end fw-bold <?= (int)$py['is_refund'] === 1 ? 'text-danger' : 'text-success' ?>">
                                <?= (int)$py['is_refund'] === 1 ? '-' : '' ?><?= format_money($py['amount']) ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($summary['payment_rows'])): ?>
                        <tr><td colspan="4" class="text-center text-muted py-4">No payments collected in this period.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="bbms-card h-100">
            <div class="bbms-card-header">
                <span><i class="bi bi-receipt-cutoff text-danger me-2"></i>Expenses, Stock Purchases &amp; Payables (<?= count($summary['expense_rows']) ?>)</span>
                <span class="badge bg-danger"><?= format_money($totals['cash_out'] + $totals['bank_out'] + $totals['payable_due']) ?></span>
            </div>
            <div class="table-responsive bbms-scroll-table">
                <table class="table table-sm table-hover align-middle mb-0 small" id="drExpensesTable" data-sortable="1">
                    <thead class="table-light">
                        <tr><th>Code</th><th>Vendor / Details</th><th>Mode</th><th class="text-end">Amount</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($summary['expense_rows'] as $ex):
                            $isDueExp = (stripos((string)$ex['payment_method'], 'Due') !== false);
                        ?>
                        <tr>
                            <td><code><?= e($ex['expense_code']) ?></code></td>
                            <td>
                                <div class="fw-semibold"><?= e($ex['vendor_name'] ?: $ex['category']) ?></div>
                                <small class="text-muted"><?= e($ex['description']) ?></small>
                            </td>
                            <td><span class="badge <?= $isDueExp ? 'bg-danger' : 'bg-secondary-subtle text-dark' ?>"><?= e($ex['payment_method']) ?></span></td>
                            <td class="text-end fw-bold <?= $isDueExp ? 'text-danger' : 'text-dark' ?>"><?= format_money($ex['amount']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($summary['expense_rows'])): ?>
                        <tr><td colspan="4" class="text-center text-muted py-4">No purchases or expenses recorded in this period.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Separation Only & Consumables Summary (if any in period) -->
<?php if (!empty($summary['separation_rows']) || !empty($summary['consumable_movements'])): ?>
<div class="row g-3 mb-3">
    <?php if (!empty($summary['separation_rows'])): ?>
    <div class="col-lg-6">
        <div class="bbms-card h-100">
            <div class="bbms-card-header">
                <span><i class="bi bi-layers-half text-danger me-2"></i>Separation Only Orders (<?= count($summary['separation_rows']) ?>)</span>
                <span class="badge bg-dark"><?= format_money($totals['separation_fees']) ?></span>
            </div>
            <div class="table-responsive bbms-scroll-table">
                <table class="table table-sm align-middle mb-0 small" id="drSepTable" data-sortable="1">
                    <thead class="table-light"><tr><th>Code</th><th>Hospital</th><th>Qty / Group</th><th>Issued / Reserved</th><th class="text-end">Fee</th></tr></thead>
                    <tbody>
                        <?php foreach ($summary['separation_rows'] as $sp): ?>
                        <tr>
                            <td><code><?= e($sp['sep_code']) ?></code></td>
                            <td><?= e($sp['hospital_name']) ?></td>
                            <td><?= (int)$sp['quantity'] ?> &bull; <?= $sp['blood_group'] ? e(format_blood_group($sp['blood_group'])) : 'General' ?></td>
                            <td><small>Iss: <?= e($sp['issued_components'] ?: '—') ?> | Res: <?= e($sp['reserved_components'] ?: '—') ?></small></td>
                            <td class="text-end fw-semibold"><?= format_money($sp['fee_amount']) ?> <small class="text-muted">(<?= e($sp['payment_method']) ?>)</small></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php if (!empty($summary['consumable_movements'])): ?>
    <div class="col-lg-6">
        <div class="bbms-card h-100">
            <div class="bbms-card-header">
                <span><i class="bi bi-box2-heart text-primary me-2"></i>Consumable Items Used / Added (<?= count($summary['consumable_movements']) ?>)</span>
            </div>
            <div class="table-responsive bbms-scroll-table">
                <table class="table table-sm align-middle mb-0 small" id="drConsTable" data-sortable="1">
                    <thead class="table-light"><tr><th>Time</th><th>Item</th><th>Type</th><th class="text-end">Change</th><th class="text-end">Balance</th></tr></thead>
                    <tbody>
                        <?php foreach ($summary['consumable_movements'] as $cm): ?>
                        <tr>
                            <td><?= e(date('h:i A', strtotime($cm['created_at']))) ?></td>
                            <td class="fw-semibold"><?= e($cm['item_name']) ?></td>
                            <td><?= e($cm['movement_type']) ?></td>
                            <td class="text-end fw-bold <?= (int)$cm['qty_change'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= (int)$cm['qty_change'] >= 0 ? '+' . (int)$cm['qty_change'] : (int)$cm['qty_change'] ?></td>
                            <td class="text-end"><?= (int)$cm['qty_after'] ?> <?= e($cm['unit_label']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- Recent Shift Handover History -->
<?php if (!empty($shiftHistory)): ?>
<div class="bbms-card mb-3">
    <div class="bbms-card-header">
        <span><i class="bi bi-journal-check text-primary me-2"></i>Shift Handover Log (گزشتہ شفٹ ہینڈ اوور ریکارڈ)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
                <tr><th>Shift #</th><th>Staff &amp; Handover To</th><th>Window</th><th class="text-end">Opening</th><th class="text-end">Cash In</th><th class="text-end">Closing Cash</th><th>Status</th><th class="bbms-no-print">View</th></tr>
            </thead>
            <tbody>
                <?php foreach ($shiftHistory as $sh): ?>
                <tr>
                    <td><code><?= e($sh['shift_code']) ?></code></td>
                    <td>
                        <strong><?= e($sh['staff_name']) ?></strong>
                        <?= $sh['handover_to'] ? ' &rarr; <span class="text-primary fw-semibold">' . e($sh['handover_to']) . '</span>' : '' ?>
                    </td>
                    <td><?= e(format_datetime($sh['started_at'])) ?> &rarr; <?= $sh['ended_at'] ? e(date('h:i A', strtotime($sh['ended_at']))) : 'Open' ?></td>
                    <td class="text-end"><?= format_money($sh['opening_cash']) ?></td>
                    <td class="text-end text-success"><?= format_money($sh['cash_in_total']) ?></td>
                    <td class="text-end fw-bold"><?= $sh['status'] === 'Closed' ? format_money($sh['closing_cash']) : 'Live' ?></td>
                    <td><?= $sh['status'] === 'Open' ? '<span class="badge bg-primary">Open</span>' : '<span class="badge bg-success-subtle text-success">Closed</span>' ?></td>
                    <td class="bbms-no-print">
                        <a href="<?= e(url('pages/daily_report.php?date=' . urlencode($sh['shift_date']) . '&scope=shift&shift_id=' . (int)$sh['id'])) ?>" class="btn btn-sm btn-outline-dark py-0 px-2">Open</a>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- Print-Only Handover Signature Block -->
<div class="d-none d-print-flex justify-content-between mt-5 pt-4">
    <div class="text-center" style="width:220px;border-top:1px solid #333;padding-top:6px;">Handed Over By (Signature)</div>
    <div class="text-center" style="width:220px;border-top:1px solid #333;padding-top:6px;">Received &amp; Verified By (Signature)</div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
