<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('laboratory.view');

bbms_simple_defaults_ensure();
bbms_lab_register_ensure();

$fromInput = trim((string)($_GET['from'] ?? ''));
$toInput = trim((string)($_GET['to'] ?? ''));
$fromDate = $fromInput !== '' ? (bbms_parse_date($fromInput) ?? '') : '';
$toDate = $toInput !== '' ? (bbms_parse_date($toInput) ?? '') : '';
$rawView = trim((string)($_GET['view'] ?? ''));
$slipFilter = trim((string)($_GET['slip_no'] ?? ''));
$qFilter = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
if (!in_array($statusFilter, ['', 'Paid', 'Due', 'Online', 'Partial'], true)) {
    $statusFilter = '';
}
if ($rawView === 'expenses') {
    $viewMode = 'expenses';
} elseif ($rawView === 'due' || ($rawView === '' && $statusFilter === 'Due')) {
    $viewMode = 'due';
    $statusFilter = 'Due';
} else {
    $viewMode = 'all';
}

$entries = [];
if ($viewMode !== 'expenses') {
    $where = ["lte.is_deleted = 0"];
    $params = [];
    if ($fromDate !== '') {
        $where[] = "lte.entry_date >= ?";
        $params[] = $fromDate;
    }
    if ($toDate !== '') {
        $where[] = "lte.entry_date >= '1970-01-01' AND lte.entry_date <= ?";
        $params[] = $toDate;
    }
    if ($slipFilter !== '') {
        $where[] = "lte.slip_no LIKE ?";
        $params[] = '%' . $slipFilter . '%';
    }
    if ($statusFilter === 'Due') {
        $where[] = "(lte.payment_status = 'Due' OR lte.due_amount > 0)";
    } elseif ($statusFilter !== '') {
        $where[] = "lte.payment_status = ?";
        $params[] = $statusFilter;
    }
    if ($qFilter !== '') {
        $like = '%' . $qFilter . '%';
        $where[] = "(lte.patient_name LIKE ? OR lte.test_procedure LIKE ? OR COALESCE(lte.ref_by, '') LIKE ? OR COALESCE(lte.dr_name, '') LIKE ? OR lte.slip_no LIKE ?)";
        array_push($params, $like, $like, $like, $like, $like);
    }
    $whereSql = implode(' AND ', $where);

    $entries = db_fetch_all(
        "SELECT lte.*, COALESCE(u.full_name, 'Staff') AS staff_name
         FROM lab_test_entries lte
         LEFT JOIN users u ON u.id = lte.created_by
         WHERE {$whereSql}
         ORDER BY lte.entry_date DESC, lte.id DESC
         LIMIT 400",
        $params
    );
}

$sumFee = 0.0;
$sumReceived = 0.0;
$sumCashReceived = 0.0;
$sumOnlineReceived = 0.0;
$sumDue = 0.0;
$sumShare = 0.0;
$sumDrShare = 0.0;
$sumSharePaid = 0.0;
$sumDrSharePaid = 0.0;
$sumNetInHand = 0.0;
$isHistAdmin = is_admin();
foreach ($entries as $r) {
    $feeR = ((float)$r['total_fee'] > 0) ? (float)$r['total_fee'] : ((float)$r['received_amount'] + (float)$r['due_amount']);
    $recR = (float)$r['received_amount'];
    $shR = (float)$r['share_amount'];
    $dshR = (float)($r['dr_share_amount'] ?? 0);
    $shPaidR = ((int)($r['share_paid'] ?? 0) === 1) ? $shR : 0.0;
    $dshPaidR = ((int)($r['dr_share_paid'] ?? 0) === 1) ? $dshR : 0.0;
    $sumFee += $feeR;
    $sumReceived += $recR;
    if (($r['payment_status'] ?? '') === 'Online') {
        $sumOnlineReceived += $recR;
    } else {
        $sumCashReceived += $recR;
    }
    $sumDue += (float)$r['due_amount'];
    $sumShare += $shR;
    $sumDrShare += $dshR;
    $sumSharePaid += $shPaidR;
    $sumDrSharePaid += $dshPaidR;
    $sumNetInHand += round($recR - $shPaidR - $dshPaidR, 2);
}

// Lab Expenses matching the selected date range (and text query if provided)
$labExpenses = [];
$sumExpTotal = 0.0;
$sumExpCash = 0.0;
$sumExpOnline = 0.0;
$sumExpDue = 0.0;
if ($viewMode !== 'due') {
    $expWhere = ["le.is_deleted = 0"];
    $expParams = [];
    if ($fromDate !== '') {
        $expWhere[] = "le.expense_date >= ?";
        $expParams[] = $fromDate;
    }
    if ($toDate !== '') {
        $expWhere[] = "le.expense_date >= '1970-01-01' AND le.expense_date <= ?";
        $expParams[] = $toDate;
    }
    if ($qFilter !== '') {
        $expWhere[] = "le.description LIKE ?";
        $expParams[] = '%' . $qFilter . '%';
    }
    $expWhereSql = implode(' AND ', $expWhere);
    $labExpenses = db_fetch_all(
        "SELECT le.*, COALESCE(u.full_name, 'Staff') AS staff_name
         FROM lab_expenses le
         LEFT JOIN users u ON u.id = le.created_by
         WHERE {$expWhereSql}
         ORDER BY le.expense_date DESC, le.id DESC
         LIMIT 300",
        $expParams
    );
    foreach ($labExpenses as $le) {
        $ea = (float)$le['amount'];
        $es = (string)($le['payment_status'] ?? 'Paid');
        $sumExpTotal += $ea;
        if ($es === 'Due') {
            $sumExpDue += $ea;
        } elseif ($es === 'Online') {
            $sumExpOnline += $ea;
        } elseif ($es !== 'Settled') {
            $sumExpCash += $ea;
        }
    }
}

$histFinalCash = round($sumCashReceived - $sumSharePaid - $sumDrSharePaid - $sumExpCash, 2);
$histFinalOnline = round($sumOnlineReceived - $sumExpOnline, 2);

$lhScopeParts = [];
if ($fromDate !== '' && $toDate !== '') {
    $lhScopeParts[] = $fromDate === $toDate ? format_date($fromDate) : (format_date($fromDate) . ' to ' . format_date($toDate));
} elseif ($fromDate !== '') {
    $lhScopeParts[] = 'From ' . format_date($fromDate);
} elseif ($toDate !== '') {
    $lhScopeParts[] = 'Up to ' . format_date($toDate);
} else {
    $lhScopeParts[] = 'All Dates';
}
if ($statusFilter !== '') {
    $lhScopeParts[] = 'Status: ' . $statusFilter;
}
if ($qFilter !== '') {
    $lhScopeParts[] = 'Search: ' . $qFilter;
}
if ($slipFilter !== '') {
    $lhScopeParts[] = 'Slip: ' . $slipFilter;
}
$lhScopeLabel = implode(' | ', $lhScopeParts);
$lhFileRaw = ($fromDate !== '' && $toDate !== '')
    ? ($fromDate === $toDate ? $fromDate : ($fromDate . '_to_' . $toDate))
    : ($fromDate !== '' ? $fromDate : ($toDate !== '' ? $toDate : date('Y-m-d')));
$lhFileSafe = preg_replace('/[^A-Za-z0-9_-]+/', '_', $lhFileRaw);

if ($viewMode === 'due') {
    $lhDocTitle = 'Lab Due List';
    $lhFileName = 'Lab_Due_List_' . $lhFileSafe . '.pdf';
    $lhDocSelector = '#lhPrintHeader, #labHistoryEntriesCard';
    $lhCountLabel = count($entries) . ' Pending';
    $waLhLines = [
        '*' . bbms_center_title() . '*',
        'LAB DUE LIST (' . $lhScopeLabel . ')',
        'Pending Patients: ' . count($entries) . ' | Total Fee: ' . format_money($sumFee) . ' | Received: ' . format_money($sumReceived) . ' | Due: ' . format_money($sumDue),
    ];
    if (!empty($entries)) {
        $waLhLines[] = '--- Due Patients ---';
        foreach (array_slice($entries, 0, 12) as $er) {
            $waLhLines[] = '#' . $er['slip_no'] . ' ' . $er['patient_name'] . ' (' . $er['test_procedure'] . ') - Due ' . format_money($er['due_amount']);
        }
    }
    $page_title = 'Due List (' . count($entries) . ' Pending)';
    $page_subtitle = 'لیب بقایا — Search, Print & Share Pending Lab Dues Date-wise or Patient-wise';
    $lhBreadcrumbLabel = 'Due List (لیب بقایا)';
    $lhPrintBtnLabel = 'Print Due List';
} elseif ($viewMode === 'expenses') {
    $lhDocTitle = 'Lab Expense Sheet';
    $lhFileName = 'Lab_Expenses_' . $lhFileSafe . '.pdf';
    $lhDocSelector = '#lhPrintHeader, #labHistoryExpensesCard';
    $lhCountLabel = count($labExpenses) . ' Expense(s)';
    $waLhLines = [
        '*' . bbms_center_title() . '*',
        'LAB EXPENSES (' . $lhScopeLabel . ')',
        'Entries: ' . count($labExpenses) . ' | Total Expense: ' . format_money($sumExpTotal) . ' (Cash: ' . format_money($sumExpCash) . ($sumExpOnline > 0 ? ' | Online: ' . format_money($sumExpOnline) : '') . ($sumExpDue > 0 ? ' | Due: ' . format_money($sumExpDue) : '') . ')',
    ];
    if (!empty($labExpenses)) {
        $waLhLines[] = '--- Expenses ---';
        foreach (array_slice($labExpenses, 0, 12) as $exr) {
            $waLhLines[] = format_date($exr['expense_date']) . ' - ' . $exr['description'] . ': ' . format_money($exr['amount']) . ' (' . ($exr['payment_status'] ?? 'Paid') . ')';
        }
    }
    $page_title = 'Lab Expense (' . count($labExpenses) . ' Entries)';
    $page_subtitle = 'لیب خرچہ — Search, Print & Share Lab Expenses Date-wise';
    $lhBreadcrumbLabel = 'Lab Expense (لیب خرچہ)';
    $lhPrintBtnLabel = 'Print Expenses';
} else {
    $lhDocTitle = 'Lab History & Cash Sheet';
    $lhFileName = 'Lab_History_' . $lhFileSafe . '.pdf';
    $lhDocSelector = '#lhPrintHeader, #labHistoryEntriesCard, #labHistoryExpensesCard, #labHistoryFinalCashCard';
    $lhCountLabel = count($entries) . ' Entries';
    $waLhLines = [
        '*' . bbms_center_title() . '*',
        'LAB HISTORY & CASH SHEET (' . $lhScopeLabel . ')',
        'Entries: ' . count($entries) . ' | Cash Received: ' . format_money($sumCashReceived) . ($sumOnlineReceived > 0 ? ' | Online: ' . format_money($sumOnlineReceived) : ''),
        'Lab Expense: ' . format_money($sumExpTotal) . ' | Ref Share: ' . format_money($sumShare) . ' | Dr Share: ' . format_money($sumDrShare) . ' | Due: ' . format_money($sumDue),
        'Final Cash in Hand: ' . format_money($histFinalCash) . (($sumOnlineReceived > 0 || $sumExpOnline > 0) ? ' | Online Net: ' . format_money($histFinalOnline) : ''),
    ];
    if (!empty($entries)) {
        $waLhLines[] = '--- Entries ---';
        foreach (array_slice($entries, 0, 10) as $er) {
            $waLhLines[] = '#' . $er['slip_no'] . ' ' . $er['patient_name'] . ' (' . $er['test_procedure'] . ') - ' . $er['payment_status'] . ' ' . format_money($er['received_amount']);
        }
    }
    $page_title = 'Lab History & Search (' . count($entries) . ' Entries)';
    $page_subtitle = 'لیب ہسٹری اور سرچ — Search previous Lab entries by Date range, Patient Name, or Slip No';
    $lhBreadcrumbLabel = 'Lab History & Search';
    $lhPrintBtnLabel = 'Print History';
}
$waLhMsg = implode("\n", $waLhLines);
$waLhHref = 'https://wa.me/?text=' . rawurlencode($waLhMsg);

$breadcrumbs = [
    ['label' => 'Home', 'url' => url('pages/dashboard.php')],
    ['label' => 'Lab Register', 'url' => url('pages/lab_register.php')],
    ['label' => $lhBreadcrumbLabel],
];
$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<a href="' . e(url('pages/lab_register.php')) . '" class="btn btn-sm btn-outline-secondary" id="btnLabHistBackSheet"><i class="bi bi-arrow-left me-1"></i>Lab Sheet</a>'
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark fw-semibold"><i class="bi bi-printer me-1"></i>' . e($lhPrintBtnLabel) . '</button>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>
<style>
@page { size: A4 landscape; margin: 7mm 8mm; }
@media print {
    html, body { font-size: 10px !important; background: #fff !important; color: #000 !important; }
    .bbms-shell, .bbms-main, .bbms-content { display: block !important; margin: 0 !important; padding: 0 !important; animation: none !important; opacity: 1 !important; transform: none !important; }
    #labHistoryTable th, #labHistoryTable td,
    #labHistoryExpensesTable th, #labHistoryExpensesTable td,
    #labHistoryFinalCashCard th, #labHistoryFinalCashCard td { padding: 3px 5px !important; font-size: 9.5px !important; border-color: #000 !important; color: #000 !important; }
    .bbms-card { margin-bottom: 6px !important; box-shadow: none !important; border-color: #000 !important; }
    #lhSummaryCardsRow { display: flex !important; flex-wrap: nowrap !important; gap: 6px !important; margin: 0 0 6px 0 !important; }
    #lhSummaryCardsRow > div { flex: 1 1 0 !important; width: auto !important; max-width: none !important; padding: 0 !important; }
    #lhSummaryCardsRow .bbms-stat-card { padding: 4px 7px !important; height: 100% !important; }
    #lhSummaryCardsRow .small { font-size: 8.5px !important; }
    #lhSummaryCardsRow .fs-5, #lhSummaryCardsRow .fs-6 { font-size: 12px !important; line-height: 1.2 !important; }
    #lhBottomPairRow { display: flex !important; flex-wrap: nowrap !important; gap: 8px !important; margin: 4px 0 0 0 !important; align-items: stretch !important; }
    #lhBottomPairRow > div { flex: 1 1 50% !important; width: 50% !important; max-width: 50% !important; padding: 0 !important; }
    #labHistoryExpensesCard, #labHistoryFinalCashCard { margin-top: 0 !important; height: 100% !important; }
}
</style>

<!-- Print / PDF Header -->
<div class="d-none d-print-block mb-2 border-bottom pb-1" id="lhPrintHeader">
    <div class="d-flex justify-content-between align-items-end">
        <div>
            <h5 class="mb-0 fw-bold text-dark"><?= e(bbms_center_title()) ?> — <?= e($lhDocTitle) ?></h5>
            <div class="small text-dark">Scope: <strong><?= e($lhScopeLabel) ?></strong> &bull; Total: <strong><?= e($lhCountLabel) ?></strong></div>
        </div>
        <div class="small text-dark">Printed: <?= e(date('d/m/Y h:i A')) ?></div>
    </div>
</div>

<!-- Filter Card -->
<div class="bbms-card p-3 mb-3 bbms-no-print">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
        <span class="small fw-bold <?= $viewMode === 'due' ? 'text-danger' : ($viewMode === 'expenses' ? 'text-dark' : 'text-primary') ?>">
            <i class="bi bi-search me-1"></i><?= $viewMode === 'due' ? 'Search Due List (بقایا تلاش کریں)' : ($viewMode === 'expenses' ? 'Search Lab Expense (لیب خرچہ تلاش کریں)' : 'Search Lab History (تاریخ، مریض یا سلپ نمبر سے تلاش کریں)') ?>
        </span>
        <div class="d-flex gap-1 flex-wrap">
            <?php
            $lhKeepQs = ($viewMode !== 'all' ? '&view=' . urlencode($viewMode) : '');
            if ($viewMode === 'all' && $statusFilter !== '') {
                $lhKeepQs .= '&status=' . urlencode($statusFilter);
            }
            if ($qFilter !== '') {
                $lhKeepQs .= '&q=' . urlencode($qFilter);
            }
            if ($viewMode !== 'expenses' && $slipFilter !== '') {
                $lhKeepQs .= '&slip_no=' . urlencode($slipFilter);
            }
            $lhResetHref = $viewMode === 'due'
                ? url('pages/lab_history.php?view=due')
                : ($viewMode === 'expenses' ? url('pages/lab_history.php?view=expenses') : url('pages/lab_history.php'));
            ?>
            <a href="<?= e(url('pages/lab_history.php?from=' . urlencode(date('d/m/Y')) . '&to=' . urlencode(date('d/m/Y')) . $lhKeepQs)) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" style="font-size:0.75rem;">Today</a>
            <a href="<?= e(url('pages/lab_history.php?from=' . urlencode(date('d/m/Y', strtotime('-4 days'))) . '&to=' . urlencode(date('d/m/Y')) . $lhKeepQs)) ?>" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.75rem;">Last 5 Days</a>
            <a href="<?= e(url('pages/lab_history.php?from=' . urlencode(date('d/m/Y', strtotime('-6 days'))) . '&to=' . urlencode(date('d/m/Y')) . $lhKeepQs)) ?>" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.75rem;">Last 7 Days</a>
            <a href="<?= e(url('pages/lab_history.php?from=' . urlencode(date('d/m/Y', strtotime('-29 days'))) . '&to=' . urlencode(date('d/m/Y')) . $lhKeepQs)) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:0.75rem;">Last 30 Days</a>
            <?php if ($viewMode === 'all'): ?>
            <a href="<?= e(url('pages/lab_history.php?view=due')) ?>" class="btn btn-sm btn-outline-danger py-0 px-2 fw-semibold" style="font-size:0.75rem;"><i class="bi bi-exclamation-circle me-1"></i>Due List</a>
            <a href="<?= e(url('pages/lab_history.php?view=expenses')) ?>" class="btn btn-sm btn-outline-dark py-0 px-2 fw-semibold" style="font-size:0.75rem;"><i class="bi bi-wallet2 me-1"></i>Lab Expense</a>
            <?php endif; ?>
        </div>
    </div>
    <form method="get" class="row g-2 align-items-end">
        <?php if ($viewMode !== 'all'): ?>
        <input type="hidden" name="view" value="<?= e($viewMode) ?>">
        <?php endif; ?>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">From Date</label>
            <input type="text" name="from" data-pk-date="1" class="form-control form-control-sm" value="<?= e($fromDate !== '' ? date('d/m/Y', strtotime($fromDate)) : '') ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">To Date</label>
            <input type="text" name="to" data-pk-date="1" class="form-control form-control-sm" value="<?= e($toDate !== '' ? date('d/m/Y', strtotime($toDate)) : '') ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="<?= $viewMode === 'expenses' ? 'col-12 col-md-6' : 'col-6 col-md-3' ?>">
            <label class="form-label small fw-semibold mb-1"><?= $viewMode === 'expenses' ? 'Expense Description / Keyword' : 'Patient / Test / Ref / Dr' ?></label>
            <input type="text" name="q" class="form-control form-control-sm" value="<?= e($qFilter) ?>" placeholder="<?= $viewMode === 'expenses' ? 'e.g. Hotel, Tea, Share...' : 'e.g. Aqeel Hussain, CBC...' ?>">
        </div>
        <?php if ($viewMode !== 'expenses'): ?>
        <div class="col-6 col-md-1">
            <label class="form-label small fw-semibold mb-1">Slip #</label>
            <input type="text" name="slip_no" class="form-control form-control-sm" value="<?= e($slipFilter) ?>" placeholder="No.">
        </div>
        <?php if ($viewMode === 'all'): ?>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Status</label>
            <select name="status" class="form-select form-select-sm" data-no-search="1">
                <option value="" <?= $statusFilter === '' ? 'selected' : '' ?>>All Statuses</option>
                <option value="Paid" <?= $statusFilter === 'Paid' ? 'selected' : '' ?>>Paid</option>
                <option value="Online" <?= $statusFilter === 'Online' ? 'selected' : '' ?>>Online</option>
                <option value="Due" <?= $statusFilter === 'Due' ? 'selected' : '' ?>>Due</option>
                <option value="Partial" <?= $statusFilter === 'Partial' ? 'selected' : '' ?>>Partial</option>
            </select>
        </div>
        <?php endif; ?>
        <?php endif; ?>
        <div class="col-6 col-md-2 d-flex gap-1">
            <button type="submit" class="btn btn-sm btn-primary flex-fill fw-semibold"><i class="bi bi-search me-1"></i>Search</button>
            <a href="<?= e($lhResetHref) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
        </div>
    </form>
</div>

<!-- Summary Strip -->
<div class="row g-2 mb-3" id="lhSummaryCardsRow">
    <?php if ($viewMode === 'due'): ?>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card p-2 px-3">
            <div class="small text-muted">Due Entries</div>
            <div class="fs-5 fw-bold text-dark"><?= count($entries) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card p-2 px-3">
            <div class="small text-muted">Total Fee</div>
            <div class="fs-5 fw-bold text-dark"><?= format_money($sumFee) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card p-2 px-3 border-success-subtle">
            <div class="small text-muted">Received (Partial)</div>
            <div class="fs-5 fw-bold text-success"><?= format_money($sumReceived) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card p-2 px-3 border-primary-subtle">
            <div class="small text-muted">Total Due (لینے ہیں)</div>
            <div class="fs-5 fw-bold text-primary"><?= format_money($sumDue) ?></div>
        </div>
    </div>
    <?php elseif ($viewMode === 'expenses'): ?>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card p-2 px-3">
            <div class="small text-muted">Expense Entries</div>
            <div class="fs-5 fw-bold text-dark"><?= count($labExpenses) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card p-2 px-3 border-danger-subtle">
            <div class="small text-muted">Total Expense (کل خرچہ)</div>
            <div class="fs-5 fw-bold text-danger"><?= format_money($sumExpTotal) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card p-2 px-3 border-warning-subtle">
            <div class="small text-muted">Paid Cash</div>
            <div class="fs-5 fw-bold text-dark"><?= format_money($sumExpCash) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card p-2 px-3">
            <div class="small text-muted">Online / Due</div>
            <div class="fs-6 fw-bold text-dark">Onl: <?= format_money($sumExpOnline) ?> | Due: <?= format_money($sumExpDue) ?></div>
        </div>
    </div>
    <?php else: ?>
    <div class="col-6 col-md">
        <div class="bbms-stat-card p-2 px-3">
            <div class="small text-muted">Matching Entries</div>
            <div class="fs-5 fw-bold text-dark"><?= count($entries) ?></div>
        </div>
    </div>
    <div class="col-6 col-md">
        <div class="bbms-stat-card p-2 px-3 border-success-subtle">
            <div class="small text-muted">Received Amount</div>
            <div class="fs-5 fw-bold text-success"><?= format_money($sumReceived) ?></div>
        </div>
    </div>
    <div class="col-6 col-md">
        <div class="bbms-stat-card p-2 px-3 border-primary-subtle">
            <div class="small text-muted">Due (لینے ہیں)</div>
            <div class="fs-5 fw-bold text-primary"><?= format_money($sumDue) ?></div>
        </div>
    </div>
    <div class="col-6 col-md">
        <div class="bbms-stat-card p-2 px-3 border-danger-subtle">
            <div class="small text-muted">Ref / Dr Shares (دینے ہیں)</div>
            <div class="fs-5 fw-bold text-danger"><?= format_money($sumShare + $sumDrShare) ?></div>
            <div class="text-muted" style="font-size:0.72rem;">Ref: <?= format_money($sumShare) ?> | Dr: <?= format_money($sumDrShare) ?></div>
        </div>
    </div>
    <div class="col-6 col-md">
        <div class="bbms-stat-card p-2 px-3 border-warning-subtle">
            <div class="small text-muted">Lab Expenses (خرچہ)</div>
            <div class="fs-5 fw-bold text-danger"><?= format_money($sumExpTotal) ?></div>
            <div class="text-muted" style="font-size:0.72rem;">Cash: <?= format_money($sumExpCash) ?><?= $sumExpOnline > 0 ? ' | Onl: ' . format_money($sumExpOnline) : '' ?><?= $sumExpDue > 0 ? ' | Due: ' . format_money($sumExpDue) : '' ?></div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if ($viewMode !== 'expenses'): ?>
<!-- Lab History / Due List Table -->
<div class="bbms-card" id="labHistoryEntriesCard">
    <div class="bbms-card-header py-2 px-3">
        <span class="fw-bold"><i class="bi <?= $viewMode === 'due' ? 'bi-exclamation-circle text-danger' : 'bi-clock-history text-primary' ?> me-2"></i><?= $viewMode === 'due' ? 'Due List (لیب بقایا)' : 'Lab Entries History' ?></span>
        <span class="badge <?= $viewMode === 'due' ? 'bg-danger' : 'bg-dark' ?>"><?= count($entries) ?> <?= count($entries) === 1 ? 'Entry' : 'Entries' ?></span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered table-hover align-middle mb-0 small" id="labHistoryTable">
            <thead class="table-light">
                <tr>
                    <th style="width:36px;" data-no-sort="1" data-row-num="1">#</th>
                    <th>Date</th>
                    <th>Slip No</th>
                    <th>Pt Name</th>
                    <th>Age / Sex</th>
                    <th>Test / Procedure</th>
                    <th>Ref By / DR</th>
                    <th class="text-center">Status</th>
                    <th class="text-end">Total Fee</th>
                    <th class="text-end">Due</th>
                    <th class="text-end">Ref Share</th>
                    <th class="text-end">Dr Share</th>
                    <th class="text-end">Received</th>
                    <th class="text-end">Net (In Hand)</th>
                    <th class="bbms-no-print text-center">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($entries as $idx => $r):
                    $shStateHist = (int)($r['share_paid'] ?? 0);
                    $hasUnpaidShare = (float)$r['share_amount'] > 0.009 && $shStateHist === 0;
                    $drShVal = (float)($r['dr_share_amount'] ?? 0);
                    $dshStateHist = (int)($r['dr_share_paid'] ?? 0);
                    $hasUnpaidDrShare = $drShVal > 0.009 && $dshStateHist === 0;
                ?>
                <tr>
                    <td class="text-muted"><?= $idx + 1 ?></td>
                    <td class="text-nowrap"><?= e(format_date($r['entry_date'])) ?></td>
                    <td><code><?= e($r['slip_no']) ?></code></td>
                    <td class="fw-semibold"><a href="<?= e(url('pages/party_ledger.php?mode=patient&q=' . urlencode((string)$r['patient_name']))) ?>" target="_blank" rel="noopener" class="text-decoration-none text-reset"><?= e($r['patient_name']) ?></a></td>
                    <td class="text-muted"><?= e($r['age_sex'] ?: '—') ?></td>
                    <td><?= e($r['test_procedure']) ?></td>
                    <td>
                        <?= e($r['ref_by'] ?: '—') ?>
                        <?= !empty($r['dr_name']) ? '<div class="text-muted" style="font-size:0.72rem;">Dr: ' . e($r['dr_name']) . '</div>' : '' ?>
                    </td>
                    <td class="text-center">
                        <?php
                        $isSettledLaterHist = ((float)$r['due_amount'] <= 0.009 && (float)$r['received_amount'] <= 0.009 && (float)$r['total_fee'] > 0.009 && stripos((string)($r['notes'] ?? ''), 'Due') !== false);
                        ?>
                        <?php if ($isSettledLaterHist): ?>
                            <span class="badge bg-info-subtle text-dark border">Settled Later</span>
                        <?php elseif ($r['payment_status'] === 'Paid'): ?>
                            <span class="badge bg-success-subtle text-success">Paid</span>
                        <?php elseif ($r['payment_status'] === 'Online'): ?>
                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Online</span>
                        <?php else: ?>
                            <span class="badge bg-warning-subtle text-dark"><?= e($r['payment_status']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end fw-semibold"><?= format_money(((float)$r['total_fee'] > 0) ? (float)$r['total_fee'] : ((float)$r['received_amount'] + (float)$r['due_amount'])) ?></td>
                    <td class="text-end <?= (float)$r['due_amount'] > 0 ? 'text-primary fw-semibold' : 'text-muted' ?>">
                        <?= (float)$r['due_amount'] > 0 ? format_money($r['due_amount']) : '—' ?>
                    </td>
                    <td class="text-end <?= $hasUnpaidShare ? 'text-danger fw-semibold' : 'text-muted' ?>">
                        <?php if ((float)$r['share_amount'] > 0): ?><?= format_money($r['share_amount']) ?><?php if ($shStateHist === 1): ?> ✓<?php elseif ($shStateHist === 2): ?> <span class="badge bg-info-subtle text-dark border" style="font-size:0.65rem;">Settled Later</span><?php endif; ?><?php else: ?>—<?php endif; ?>
                    </td>
                    <td class="text-end <?= $hasUnpaidDrShare ? 'text-danger fw-semibold' : 'text-muted' ?>">
                        <?php if ($drShVal > 0): ?><?= format_money($drShVal) ?><?php if ($dshStateHist === 1): ?> ✓<?php elseif ($dshStateHist === 2): ?> <span class="badge bg-info-subtle text-dark border" style="font-size:0.65rem;">Settled Later</span><?php endif; ?><?php else: ?>—<?php endif; ?>
                    </td>
                    <td class="text-end fw-semibold"><?= format_money($r['received_amount']) ?></td>
                    <?php
                    $histNet = round((float)$r['received_amount'] - ($shStateHist === 1 ? (float)$r['share_amount'] : 0.0) - ($dshStateHist === 1 ? $drShVal : 0.0), 2);
                    ?>
                    <td class="text-end fw-bold text-success"><?= format_money($histNet) ?></td>
                    <td class="bbms-no-print text-center text-nowrap">
                        <?php if ((float)$r['due_amount'] > 0.009 && has_any_perm(['laboratory.edit', 'laboratory.create', 'finance.create'])): ?>
                        <button type="button"
                                class="btn btn-sm btn-primary py-0 px-2 me-1 lh-btn-collect"
                                data-id="<?= (int)$r['id'] ?>"
                                data-slip="<?= e($r['slip_no']) ?>"
                                data-patient="<?= e($r['patient_name']) ?>"
                                data-date="<?= e(format_date($r['entry_date'])) ?>"
                                data-due="<?= e(number_format((float)$r['due_amount'], 2, '.', '')) ?>"
                                title="Collect Due Payment">
                            <i class="bi bi-cash-coin me-1"></i>Collect
                        </button>
                        <?php endif; ?>
                        <?php if ($isHistAdmin): ?>
                        <a href="<?= e(url('pages/lab_register.php?scope=day&date=' . urlencode($r['entry_date']))) ?>" class="btn btn-sm btn-outline-primary py-0 px-2">Open</a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($entries)): ?>
                <tr><td colspan="15" class="text-center text-muted py-4">No lab entries match these search filters.</td></tr>
                <?php endif; ?>
            </tbody>
            <?php if (!empty($entries)): ?>
            <tfoot class="table-light fw-bold">
                <tr>
                    <td colspan="8" class="text-end">Total (<?= count($entries) ?> Entries):</td>
                    <td class="text-end"><?= format_money($sumFee) ?></td>
                    <td class="text-end text-primary"><?= format_money($sumDue) ?></td>
                    <td class="text-end text-danger"><?= format_money($sumShare) ?></td>
                    <td class="text-end text-danger"><?= format_money($sumDrShare) ?></td>
                    <td class="text-end text-success"><?= format_money($sumReceived) ?></td>
                    <td class="text-end text-success fs-6"><?= format_money($sumNetInHand) ?></td>
                    <td class="bbms-no-print"></td>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>
<?php endif; ?>

<?php if ($viewMode !== 'due'): ?>
<div class="row g-3 <?= $viewMode === 'expenses' ? '' : 'mt-1' ?>" id="lhBottomPairRow">
<div class="<?= $viewMode === 'all' ? 'col-12 col-lg-6' : 'col-12' ?>">
<!-- Lab Expenses History -->
<div class="bbms-card h-100" id="labHistoryExpensesCard">
    <div class="bbms-card-header py-2 px-3">
        <span class="fw-bold"><i class="bi bi-wallet2 text-danger me-2"></i>Lab Expenses (لیب خرچہ)</span>
        <span class="badge bg-danger"><?= count($labExpenses) ?> <?= count($labExpenses) === 1 ? 'Expense' : 'Expenses' ?></span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered table-hover align-middle mb-0 small" id="labHistoryExpensesTable">
            <thead class="table-light">
                <tr>
                    <th style="width:36px;" data-no-sort="1" data-row-num="1">#</th>
                    <th>Date</th>
                    <th>Description</th>
                    <th class="text-center">Status</th>
                    <th class="text-end">Amount</th>
                    <th>Staff</th>
                    <?php if ($isHistAdmin): ?><th class="bbms-no-print text-center" data-no-sort="1">Day Sheet</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($labExpenses as $ei => $le):
                    $leStat = (string)($le['payment_status'] ?? 'Paid');
                ?>
                <tr>
                    <td class="text-muted"><?= $ei + 1 ?></td>
                    <td class="text-nowrap"><?= e(format_date($le['expense_date'])) ?></td>
                    <td class="fw-semibold"><?= e($le['description']) ?></td>
                    <td class="text-center">
                        <?php if ($leStat === 'Due'): ?>
                            <span class="badge bg-warning-subtle text-dark border border-warning">Due</span>
                        <?php elseif ($leStat === 'Online'): ?>
                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Online</span>
                        <?php elseif ($leStat === 'Settled'): ?>
                            <span class="badge bg-secondary-subtle text-dark border">Settled</span>
                        <?php else: ?>
                            <span class="badge bg-success-subtle text-success">Paid</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end fw-bold text-danger"><?= format_money($le['amount']) ?></td>
                    <td class="text-muted"><?= e($le['staff_name'] ?? 'Staff') ?></td>
                    <?php if ($isHistAdmin): ?>
                    <td class="bbms-no-print text-center">
                        <a href="<?= e(url('pages/lab_register.php?scope=day&date=' . urlencode($le['expense_date']))) ?>" class="btn btn-sm btn-outline-primary py-0 px-2">Open</a>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($labExpenses)): ?>
                <tr><td colspan="<?= $isHistAdmin ? 7 : 6 ?>" class="text-center text-muted py-3">No lab expenses recorded for the selected date range.</td></tr>
                <?php endif; ?>
            </tbody>
            <?php if (!empty($labExpenses)): ?>
            <tfoot class="table-light fw-bold">
                <tr>
                    <td colspan="4" class="text-end">Total Expense:</td>
                    <td class="text-end text-danger fs-6"><?= format_money($sumExpTotal) ?></td>
                    <td colspan="<?= $isHistAdmin ? 2 : 1 ?>"></td>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>
</div>
<?php endif; ?>

<?php if ($viewMode === 'all'): ?>
<div class="col-12 col-lg-6">
<!-- Final Remaining Cash Summary -->
<div class="bbms-card h-100 border-success" id="labHistoryFinalCashCard">
    <div class="bbms-card-header py-2 px-3 bg-success-subtle text-dark fw-bold">
        <span><i class="bi bi-cash-coin text-success me-2"></i>Final Remaining Cash in Hand (بقایا نقد رقم)</span>
    </div>
    <div class="p-2 px-3">
        <table class="table table-sm table-bordered mb-0 small">
            <tr>
                <td class="text-muted">Total Lab Received (Cash)</td>
                <td class="text-end fw-bold text-success">+ <?= format_money($sumCashReceived) ?></td>
            </tr>
            <?php if ($sumSharePaid > 0 || $sumDrSharePaid > 0): ?>
            <tr>
                <td class="text-muted">Paid Shares (Ref + Dr)</td>
                <td class="text-end fw-semibold text-danger">- <?= format_money($sumSharePaid + $sumDrSharePaid) ?></td>
            </tr>
            <?php endif; ?>
            <tr>
                <td class="text-muted">Lab Expenses (Cash)</td>
                <td class="text-end fw-semibold text-danger">- <?= format_money($sumExpCash) ?></td>
            </tr>
            <tr class="table-success fw-bold border-top border-2">
                <td class="fs-6">Final Cash in Hand (کیش ان ہینڈ)</td>
                <td class="text-end fs-5 text-dark"><?= format_money($histFinalCash) ?></td>
            </tr>
            <?php if ($sumOnlineReceived > 0 || $sumExpOnline > 0): ?>
            <tr class="table-info fw-semibold">
                <td>Online Balance (آن لائن نیٹ)</td>
                <td class="text-end text-info-emphasis"><?= format_money($histFinalOnline) ?></td>
            </tr>
            <?php endif; ?>
        </table>
    </div>
</div>
</div>
<?php endif; ?>
<?php if ($viewMode !== 'due'): ?></div><?php endif; ?>

<!-- Bottom Export / Share / Print Bar -->
<div class="mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2 bbms-no-print" id="lhBottomExportBar">
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= e(url('pages/lab_register.php')) ?>" class="btn btn-sm btn-outline-secondary fw-semibold"><i class="bi bi-arrow-left me-1"></i>Back to Lab Sheet</a>
        <?php if ($viewMode !== 'due'): ?>
        <a href="<?= e(url('pages/lab_history.php?view=due')) ?>" class="btn btn-sm btn-outline-danger fw-semibold"><i class="bi bi-exclamation-circle me-1"></i>Due List</a>
        <?php endif; ?>
        <?php if ($viewMode !== 'expenses'): ?>
        <a href="<?= e(url('pages/lab_history.php?view=expenses')) ?>" class="btn btn-sm btn-outline-dark fw-semibold"><i class="bi bi-wallet2 me-1"></i>Lab Expense</a>
        <?php endif; ?>
        <?php if ($viewMode !== 'all'): ?>
        <a href="<?= e(url('pages/lab_history.php')) ?>" class="btn btn-sm btn-outline-primary fw-semibold"><i class="bi bi-clock-history me-1"></i>Full Lab History</a>
        <?php endif; ?>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" id="btnDownloadLabHistory"
                data-doc-download="1"
                data-doc-selector="<?= e($lhDocSelector) ?>"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e($lhFileName) ?>"
                data-doc-title="<?= e($lhDocTitle . ' - ' . $lhScopeLabel) ?>">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </button>
        <a href="<?= e($waLhHref) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success fw-semibold" id="btnWaLabHistory"
                data-doc-whatsapp="1"
                data-wa-url="<?= e($waLhHref) ?>"
                data-doc-selector="<?= e($lhDocSelector) ?>"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e($lhFileName) ?>"
                data-share-title="<?= e($lhDocTitle . ' - ' . $lhScopeLabel) ?>"
                data-share-text="<?= e($waLhMsg) ?>">
            <i class="bi bi-whatsapp me-1"></i>WhatsApp PDF
        </a>
        <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold" id="btnShareLabHistory"
                data-doc-share="1"
                data-doc-selector="<?= e($lhDocSelector) ?>"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e($lhFileName) ?>"
                data-share-title="<?= e($lhDocTitle . ' - ' . $lhScopeLabel) ?>"
                data-share-text="<?= e($waLhMsg) ?>">
            <i class="bi bi-share me-1"></i>Share PDF
        </button>
        <button type="button" onclick="window.print()" class="btn btn-sm btn-dark fw-semibold" id="btnPrintLabHistoryBottom">
            <i class="bi bi-printer me-1"></i><?= e($lhPrintBtnLabel) ?>
        </button>
    </div>
</div>

<!-- Collect Lab Due Modal (directly from Due List / History) -->
<div class="modal fade bbms-no-print" id="lhCollectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <form method="post" action="<?= e(url('pages/lab_register.php')) ?>" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="collect_lab_due">
            <input type="hidden" name="entry_id" id="lhColId" value="">
            <input type="hidden" name="ret_to" value="due_list">
            <div class="modal-header py-2 bg-primary-subtle">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-cash-coin me-1"></i>Collect Lab Due</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="mb-2 p-2 rounded bg-light border">
                    <div class="fw-bold" id="lhColPatient"></div>
                    <div class="text-muted">Slip #<span id="lhColSlip"></span> &bull; <span id="lhColDate"></span></div>
                </div>
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">Amount to Collect (PKR) *</label>
                    <input type="number" step="0.01" min="0.01" name="collect_amount" id="lhColAmt" class="form-control form-control-sm fw-bold" required>
                </div>
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">Payment Mode</label>
                    <select name="collect_mode" class="form-select form-select-sm" data-no-search="1">
                        <option value="Paid">Cash (Paid)</option>
                        <option value="Online">Online</option>
                    </select>
                </div>
                <div class="mb-1">
                    <label class="form-label fw-semibold mb-1">Collection Date</label>
                    <input type="text" name="collect_date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y')) ?>" required>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary fw-semibold">Confirm Collect</button>
            </div>
        </form>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const modEl = document.getElementById('lhCollectModal');
    if (!modEl) return;
    const modal = new bootstrap.Modal(modEl);
    document.querySelectorAll('.lh-btn-collect').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('lhColId').value = btn.dataset.id || '';
            document.getElementById('lhColPatient').textContent = btn.dataset.patient || '';
            document.getElementById('lhColSlip').textContent = btn.dataset.slip || '';
            document.getElementById('lhColDate').textContent = btn.dataset.date || '';
            const amtEl = document.getElementById('lhColAmt');
            amtEl.value = btn.dataset.due || '';
            amtEl.max = btn.dataset.due || '';
            modal.show();
        });
    });
});
</script>
<?php include __DIR__ . '/../includes/layout_end.php'; ?>
