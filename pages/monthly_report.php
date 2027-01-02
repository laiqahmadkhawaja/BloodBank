<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_any_perm(['reports.view', 'laboratory.view', 'finance.view']);

bbms_simple_defaults_ensure();
bbms_lab_register_ensure();
bbms_staff_salary_ensure();

$monthParam = trim((string)($_GET['month'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
    $monthParam = ((int)date('j') <= 5) ? date('Y-m', strtotime('first day of last month')) : date('Y-m');
}
$startDate = $monthParam . '-01';
$endDate = date('Y-m-t', strtotime($startDate));
$monthLabel = date('F Y', strtotime($startDate));
$thisMonthYm = date('Y-m');
$lastMonthYm = date('Y-m', strtotime('first day of last month'));

// 1. Blood Bank Monthly Summary (using exact shift/day aggregator across the month)
$bbSummary = bbms_get_daily_working_summary($startDate, null, $startDate . ' 00:00:00', $endDate . ' 23:59:59', 0.0);
$bbTotals = $bbSummary['totals'];
$bbGm = $bbSummary['group_movement'] ?? [];
$bbPatientCount = (int)db_fetch_val(
    "SELECT COUNT(DISTINCT patient_id) FROM blood_issues WHERE is_deleted = 0 AND DATE(issue_datetime) BETWEEN ? AND ?",
    [$startDate, $endDate],
    'ss'
);

// 2. Lab Monthly Summary (lab_test_entries + lab_expenses)
$labEntries = db_fetch_all(
    "SELECT * FROM lab_test_entries WHERE is_deleted = 0 AND entry_date BETWEEN ? AND ?",
    [$startDate, $endDate],
    'ss'
);
$labCount = count($labEntries);
$labUsCount = 0;
$labBilled = 0.0;
$labCashRec = 0.0;
$labOnlineRec = 0.0;
$labDue = 0.0;
foreach ($labEntries as $le) {
    $proc = strtolower((string)($le['test_procedure'] ?? ''));
    if (trim((string)($le['dr_name'] ?? '')) !== '' || strpos($proc, 'u/s') !== false || strpos($proc, 'ultrasound') !== false) {
        $labUsCount++;
    }
    $fee = ((float)$le['total_fee'] > 0) ? (float)$le['total_fee'] : ((float)$le['received_amount'] + (float)$le['due_amount']);
    $rec = (float)$le['received_amount'];
    $labBilled += $fee;
    if (($le['payment_status'] ?? '') === 'Online') {
        $labOnlineRec += $rec;
    } else {
        $labCashRec += $rec;
    }
    $labDue += (float)$le['due_amount'];
}

$labExps = db_fetch_all(
    "SELECT * FROM lab_expenses WHERE is_deleted = 0 AND expense_date BETWEEN ? AND ?",
    [$startDate, $endDate],
    'ss'
);
$labExpCash = 0.0;
$labExpOnline = 0.0;
$labExpDue = 0.0;
foreach ($labExps as $lx) {
    $ea = (float)$lx['amount'];
    $es = (string)($lx['payment_status'] ?? 'Paid');
    if ($es === 'Due') {
        $labExpDue += $ea;
    } elseif ($es === 'Online') {
        $labExpOnline += $ea;
    } elseif ($es !== 'Settled') {
        $labExpCash += $ea;
    }
}
$labExpTotal = round($labExpCash + $labExpOnline + $labExpDue, 2);
$labNetCash = round($labCashRec - $labExpCash, 2);

// 3. Staff Salary Record Summary
$salarySummary = bbms_get_monthly_salary_summary($monthParam);
$sTot = $salarySummary['totals'];

// 4. Combined Totals
$combBilled = round((float)$bbTotals['sales_billed'] + $labBilled, 2);
$combCashIn = round((float)$bbTotals['cash_in'] - (float)$bbTotals['cash_refund'] + $labCashRec, 2);
$combBankIn = round((float)$bbTotals['bank_in'] - (float)$bbTotals['bank_refund'] + $labOnlineRec, 2);
$combDueRecv = round((float)$bbTotals['receivable_due'] + $labDue, 2);
$combDuePay = round((float)$bbTotals['payable_due'] + $labExpDue, 2);
$combCashOut = round((float)$bbTotals['cash_out'] + $labExpCash, 2);
$combNetCash = round($combCashIn - $combCashOut, 2);

$page_title = 'Monthly Report — Blood Bank & Lab (' . $monthLabel . ')';
$page_subtitle = 'Complete monthly summary (' . format_date($startDate) . ' to ' . format_date($endDate) . ') across Blood Bank, Lab & Staff Salary';
$breadcrumbs = [['label' => 'Monthly Report']];
$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<a href="' . e(url('pages/staff_salary.php?month=' . urlencode($monthParam))) . '" class="btn btn-sm btn-outline-primary fw-semibold"><i class="bi bi-wallet2 me-1"></i>Staff Salary</a>'
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark fw-semibold"><i class="bi bi-printer me-1"></i>Print Report</button>'
    . '</div>';
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="bbms-card p-3 mb-3 bbms-no-print">
    <form method="get" class="d-flex gap-2 align-items-end flex-wrap">
        <div>
            <label class="form-label small fw-bold mb-1">Select Month (مہینہ منتخب کریں)</label>
            <input type="month" name="month" class="form-control form-control-sm fw-bold" value="<?= e($monthParam) ?>" onchange="this.form.submit()">
        </div>
        <a href="<?= e(url('pages/monthly_report.php?month=' . urlencode($lastMonthYm))) ?>" class="btn btn-sm <?= $monthParam === $lastMonthYm ? 'btn-dark fw-semibold' : 'btn-outline-secondary' ?>">Last Month</a>
        <a href="<?= e(url('pages/monthly_report.php?month=' . urlencode($thisMonthYm))) ?>" class="btn btn-sm <?= $monthParam === $thisMonthYm ? 'btn-dark fw-semibold' : 'btn-outline-secondary' ?>">This Month</a>
    </form>
</div>

<!-- COMBINED GRAND SUMMARY -->
<div class="bbms-card p-3 mb-3 border border-dark-subtle">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pb-2 mb-3 border-bottom">
        <h5 class="fw-bold mb-0"><i class="bi bi-calendar3 text-primary me-2"></i>Combined Monthly Summary &mdash; <?= e($monthLabel) ?></h5>
        <span class="badge bg-dark"><?= e(format_date($startDate)) ?> &ndash; <?= e(format_date($endDate)) ?></span>
    </div>
    <div class="row g-2">
        <div class="col-6 col-md-2">
            <div class="border rounded p-2 bg-light h-100">
                <div class="text-muted" style="font-size:0.74rem;">Total Billed</div>
                <div class="fw-bold text-dark fs-6"><?= format_money($combBilled) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-2">
            <div class="border border-success-subtle rounded p-2 bg-success-subtle bg-opacity-10 h-100">
                <div class="text-success fw-semibold" style="font-size:0.74rem;">Cash Received</div>
                <div class="fw-bold text-success fs-6"><?= format_money($combCashIn) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-2">
            <div class="border border-info-subtle rounded p-2 bg-info-subtle bg-opacity-10 h-100">
                <div class="text-info-emphasis fw-semibold" style="font-size:0.74rem;">Online / Bank</div>
                <div class="fw-bold text-info-emphasis fs-6"><?= format_money($combBankIn) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-2">
            <div class="border border-danger-subtle rounded p-2 bg-danger-subtle bg-opacity-10 h-100">
                <div class="text-danger fw-semibold" style="font-size:0.74rem;">Due (Receivable)</div>
                <div class="fw-bold text-danger fs-6"><?= format_money($combDueRecv) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-2">
            <div class="border border-warning-subtle rounded p-2 bg-warning-subtle bg-opacity-10 h-100">
                <div class="text-warning-emphasis fw-semibold" style="font-size:0.74rem;">Cash Expenses</div>
                <div class="fw-bold text-warning-emphasis fs-6"><?= format_money($combCashOut) ?></div>
                <div class="text-muted" style="font-size:0.68rem;">Payable Due: <?= format_money($combDuePay) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-2">
            <div class="border border-dark rounded p-2 bg-dark text-white h-100">
                <div style="font-size:0.74rem; opacity:0.85;">Net Cash (BB + Lab)</div>
                <div class="fw-bold fs-6"><?= format_money($combNetCash) ?></div>
            </div>
        </div>
    </div>
</div>

<!-- BLOOD BANK & LAB SIDE BY SIDE -->
<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="bbms-card h-100">
            <div class="bbms-card-header bg-danger-subtle bg-opacity-25 fw-bold">
                <span><i class="bi bi-droplet-fill text-danger me-2"></i>Blood Bank (بلڈ بینک)</span>
                <a href="<?= e(url('pages/simple_reports.php?from=' . urlencode($startDate) . '&to=' . urlencode($endDate))) ?>" class="btn btn-sm btn-outline-danger py-0 px-2 bbms-no-print">Detailed Report</a>
            </div>
            <div class="p-3">
                <table class="table table-sm mb-0">
                    <tbody>
                        <tr><td class="text-muted">Patients Dealt / Issue Bills</td><td class="text-end fw-bold"><?= $bbPatientCount ?> Patients &bull; <?= (int)$bbTotals['out_tx_count'] ?> Bills</td></tr>
                        <tr><td class="text-muted">Stock In (Buy / Donor / Sep)</td><td class="text-end fw-bold text-primary"><?= (int)$bbTotals['bags_in'] ?> Bags <small class="text-muted fw-normal">(Buy: <?= (int)$bbTotals['bags_in_purchased'] ?>, Donor: <?= max(0, (int)$bbTotals['bags_in_donated'] - (int)$bbTotals['bags_in_separation']) ?>, Sep: <?= (int)$bbTotals['bags_in_separation'] ?>)</small></td></tr>
                        <tr><td class="text-muted">Stock Out / Issued</td><td class="text-end fw-bold text-danger"><?= (int)$bbTotals['bags_out'] ?> Bags</td></tr>
                        <tr><td class="text-muted">Discarded</td><td class="text-end fw-bold"><?= (int)$bbTotals['bags_discarded'] ?> Bags</td></tr>
                        <tr><td class="text-muted">Separation Only</td><td class="text-end fw-bold"><?= (int)$bbTotals['separation_count'] ?> Order(s) (<?= format_money($bbTotals['separation_fees']) ?>)</td></tr>
                        <tr><td class="text-muted">Total Sales Billed</td><td class="text-end fw-bold"><?= format_money($bbTotals['sales_billed']) ?></td></tr>
                        <tr><td class="text-muted">Cash Received (Net of Refunds)</td><td class="text-end fw-bold text-success"><?= format_money((float)$bbTotals['cash_in'] - (float)$bbTotals['cash_refund']) ?></td></tr>
                        <tr><td class="text-muted">Online / Bank Received</td><td class="text-end fw-bold text-info-emphasis"><?= format_money((float)$bbTotals['bank_in'] - (float)$bbTotals['bank_refund']) ?></td></tr>
                        <tr><td class="text-muted">Receivable Due (لینے ہیں)</td><td class="text-end fw-bold text-danger"><?= format_money($bbTotals['receivable_due']) ?></td></tr>
                        <tr><td class="text-muted">Payable Due (دینے ہیں)</td><td class="text-end fw-bold text-primary"><?= format_money($bbTotals['payable_due']) ?></td></tr>
                        <tr><td class="text-muted">Cash Expenses &amp; Purchases</td><td class="text-end fw-bold text-warning-emphasis">-<?= format_money($bbTotals['cash_out']) ?></td></tr>
                        <tr class="table-light"><td class="fw-bold">Blood Bank Net Cash</td><td class="text-end fw-bold fs-6 text-dark"><?= format_money($bbTotals['net_cash_hand']) ?></td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="bbms-card h-100">
            <div class="bbms-card-header bg-primary-subtle bg-opacity-25 fw-bold">
                <span><i class="bi bi-clipboard2-pulse text-primary me-2"></i>Laboratory &amp; Ultrasound (لیب)</span>
                <a href="<?= e(url('pages/lab_history.php?from=' . urlencode(format_date($startDate)) . '&to=' . urlencode(format_date($endDate)))) ?>" class="btn btn-sm btn-outline-primary py-0 px-2 bbms-no-print">Lab History</a>
            </div>
            <div class="p-3">
                <table class="table table-sm mb-0">
                    <tbody>
                        <tr><td class="text-muted">Total Lab Entries / Patients</td><td class="text-end fw-bold"><?= $labCount ?> Entries</td></tr>
                        <tr><td class="text-muted">Ultrasound (U/S) Entries</td><td class="text-end fw-bold text-primary"><?= $labUsCount ?> U/S</td></tr>
                        <tr><td class="text-muted">Other Lab Tests</td><td class="text-end fw-bold"><?= max(0, $labCount - $labUsCount) ?> Tests</td></tr>
                        <tr><td class="text-muted">Total Lab Fee Billed</td><td class="text-end fw-bold"><?= format_money($labBilled) ?></td></tr>
                        <tr><td class="text-muted">Lab Cash Received</td><td class="text-end fw-bold text-success"><?= format_money($labCashRec) ?></td></tr>
                        <tr><td class="text-muted">Lab Online / Bank Received</td><td class="text-end fw-bold text-info-emphasis"><?= format_money($labOnlineRec) ?></td></tr>
                        <tr><td class="text-muted">Lab Due (بقایا لینے ہیں)</td><td class="text-end fw-bold text-danger"><?= format_money($labDue) ?></td></tr>
                        <tr><td class="text-muted">Lab Cash Expenses</td><td class="text-end fw-bold text-warning-emphasis">-<?= format_money($labExpCash) ?></td></tr>
                        <tr><td class="text-muted">Lab Online / Due Expenses</td><td class="text-end fw-bold">Online: <?= format_money($labExpOnline) ?> &bull; Due: <?= format_money($labExpDue) ?></td></tr>
                        <tr class="table-light"><td class="fw-bold">Lab Net Cash</td><td class="text-end fw-bold fs-6 text-dark"><?= format_money($labNetCash) ?></td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- BLOOD GROUP MOVEMENT BREAKDOWN -->
<div class="bbms-card mb-3">
    <div class="bbms-card-header fw-bold">
        <span><i class="bi bi-droplet-half text-danger me-2"></i>Blood Group Monthly Movement (<?= e($monthLabel) ?>)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-bordered text-center align-middle mb-0 small" data-no-sort="1">
            <thead class="table-light">
                <tr>
                    <th class="text-start">Movement</th>
                    <?php foreach (get_blood_groups() as $bg): ?><th class="text-danger"><?= e(format_blood_group($bg)) ?></th><?php endforeach; ?>
                    <th class="text-info-emphasis">FFP</th>
                    <th>Total</th>
                </tr>
            </thead>
            <tbody>
                <tr class="text-primary">
                    <td class="text-start fw-semibold">Stock In (+)</td>
                    <?php foreach (get_blood_groups() as $bg): ?><td><?= (int)($bbGm[$bg]['in'] ?? 0) ?></td><?php endforeach; ?>
                    <td><?= (int)($bbGm['FFP']['in'] ?? 0) ?></td>
                    <td class="fw-bold"><?= (int)$bbTotals['bags_in'] ?></td>
                </tr>
                <tr class="text-danger">
                    <td class="text-start fw-semibold">Stock Out (-)</td>
                    <?php foreach (get_blood_groups() as $bg): ?><td><?= (int)($bbGm[$bg]['out'] ?? 0) ?></td><?php endforeach; ?>
                    <td><?= (int)($bbGm['FFP']['out'] ?? 0) ?></td>
                    <td class="fw-bold"><?= (int)$bbTotals['bags_out'] ?></td>
                </tr>
                <tr class="text-secondary">
                    <td class="text-start fw-semibold">Discarded (-)</td>
                    <?php foreach (get_blood_groups() as $bg): ?><td><?= (int)($bbGm[$bg]['discard'] ?? 0) ?></td><?php endforeach; ?>
                    <td><?= (int)($bbGm['FFP']['discard'] ?? 0) ?></td>
                    <td class="fw-bold"><?= (int)$bbTotals['bags_discarded'] ?></td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<!-- STAFF SALARY RECORD SUMMARY -->
<div class="bbms-card">
    <div class="bbms-card-header fw-bold">
        <span><i class="bi bi-wallet2 text-primary me-2"></i>Staff Salary Summary (<?= e($monthLabel) ?> &mdash; Record Only)</span>
        <a href="<?= e(url('pages/staff_salary.php?month=' . urlencode($monthParam))) ?>" class="btn btn-sm btn-outline-primary py-0 px-2 bbms-no-print">Open Salary Sheet</a>
    </div>
    <div class="p-3">
        <div class="row g-2 text-center">
            <div class="col-6 col-md-3">
                <div class="border rounded p-2">
                    <div class="small text-muted">Active Staff</div>
                    <div class="fw-bold fs-5"><?= (int)$sTot['staff_count'] ?> <small class="text-muted fs-6">(Paid: <?= (int)$sTot['paid_count'] ?> / Pending: <?= (int)$sTot['pending_count'] ?>)</small></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="border rounded p-2">
                    <div class="small text-muted">Total Payroll</div>
                    <div class="fw-bold fs-5"><?= format_money($sTot['payroll_total']) ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="border rounded p-2">
                    <div class="small text-success">Paid Salary</div>
                    <div class="fw-bold fs-5 text-success"><?= format_money($sTot['paid_total']) ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="border rounded p-2">
                    <div class="small text-danger">Pending Salary</div>
                    <div class="fw-bold fs-5 text-danger"><?= format_money($sTot['remaining_total']) ?></div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
