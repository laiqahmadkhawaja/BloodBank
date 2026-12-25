<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('issues.view');

bbms_simple_defaults_ensure();
bbms_staff_sheet_ensure();

$fromInput = trim((string)($_GET['from'] ?? ''));
$toInput = trim((string)($_GET['to'] ?? ''));
$fromDate = $fromInput !== '' ? (bbms_parse_date($fromInput) ?? '') : '';
$toDate = $toInput !== '' ? (bbms_parse_date($toInput) ?? '') : '';
$rawView = trim((string)($_GET['view'] ?? ''));
$qFilter = trim((string)($_GET['q'] ?? ''));
$typeFilter = trim((string)($_GET['entry_type'] ?? ''));
if (!in_array($typeFilter, ['', 'OUT', 'IN', 'BLEED', 'DISC', 'DUE_REC', 'SEP', 'CONS_IN'], true)) {
    $typeFilter = '';
}
$statusFilter = trim((string)($_GET['status'] ?? ''));
if (!in_array($statusFilter, ['', 'Paid', 'Online', 'Due', 'Partial', 'Settled'], true)) {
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
    $where = ["sme.is_deleted = 0"];
    $params = [];
    if ($fromDate !== '') {
        $where[] = "sme.sheet_date >= ?";
        $params[] = $fromDate;
    }
    if ($toDate !== '') {
        $where[] = "sme.sheet_date <= ?";
        $params[] = $toDate;
    }
    if ($typeFilter !== '') {
        $where[] = "sme.entry_type = ?";
        $params[] = $typeFilter;
    }
    if ($statusFilter === 'Due') {
        $where[] = "(sme.payment_status = 'Due' OR sme.due_amount > 0)";
    } elseif ($statusFilter !== '' && $statusFilter !== 'Settled') {
        $where[] = "sme.payment_status = ?";
        $params[] = $statusFilter;
    }
    if ($qFilter !== '') {
        $like = '%' . $qFilter . '%';
        $where[] = "(sme.party_name LIKE ? OR sme.hospital_ref LIKE ? OR sme.bag_no LIKE ? OR sme.slip_no LIKE ? OR sme.blood_group LIKE ? OR sme.notes LIKE ?)";
        array_push($params, $like, $like, $like, $like, $like, $like);
    }
    $whereSql = implode(' AND ', $where);
    $entries = db_fetch_all(
        "SELECT sme.*, COALESCE(NULLIF(u.full_name, ''), u.username, 'Staff') AS staff_name
         FROM staff_manual_entries sme
         LEFT JOIN users u ON u.id = sme.created_by
         WHERE {$whereSql}
         ORDER BY sme.sheet_date DESC, sme.id DESC
         LIMIT 500",
        $params
    );
}

$sumBilled = 0.0;
$sumRec = 0.0;
$sumDue = 0.0;
$sumCashOut = 0.0;
foreach ($entries as $r) {
    $sumBilled += (float)$r['billed_amount'];
    $sumRec += (float)$r['received_amount'];
    $sumDue += (float)$r['due_amount'];
    $sumCashOut += (float)$r['cash_out_amount'];
}

$expenses = [];
$expWhere = ["smx.is_deleted = 0"];
$expParams = [];
if ($fromDate !== '') {
    $expWhere[] = "smx.expense_date >= ?";
    $expParams[] = $fromDate;
}
if ($toDate !== '') {
    $expWhere[] = "smx.expense_date <= ?";
    $expParams[] = $toDate;
}
if ($viewMode === 'expenses' && $statusFilter !== '' && in_array($statusFilter, ['Paid', 'Online', 'Due', 'Settled'], true)) {
    $expWhere[] = "smx.payment_status = ?";
    $expParams[] = $statusFilter;
}
if ($viewMode === 'expenses' && $qFilter !== '') {
    $expWhere[] = "smx.description LIKE ?";
    $expParams[] = '%' . $qFilter . '%';
}
$expSql = implode(' AND ', $expWhere);
if ($viewMode === 'expenses' || $viewMode === 'all') {
    $expenses = db_fetch_all(
        "SELECT smx.*, COALESCE(NULLIF(u.full_name, ''), u.username, 'Staff') AS staff_name
         FROM staff_manual_expenses smx
         LEFT JOIN users u ON u.id = smx.created_by
         WHERE {$expSql}
         ORDER BY smx.expense_date DESC, smx.id DESC
         LIMIT 400",
        $expParams
    );
}

$sumExpTotal = 0.0;
$sumExpCash = 0.0;
$sumExpOnline = 0.0;
$sumExpDue = 0.0;
foreach ($expenses as $ex) {
    if (($ex['payment_status'] ?? '') === 'Settled') {
        continue;
    }
    $amt = (float)$ex['amount'];
    $sumExpTotal += $amt;
    if (($ex['payment_status'] ?? '') === 'Due') {
        $sumExpDue += $amt;
    } elseif (($ex['payment_status'] ?? '') === 'Online') {
        $sumExpOnline += $amt;
    } else {
        $sumExpCash += $amt;
    }
}

if (($_GET['export'] ?? '') === 'csv') {
    if ($viewMode === 'expenses') {
        $csv = [];
        foreach ($expenses as $idx => $ex) {
            $csv[] = [$idx + 1, $ex['expense_date'], $ex['description'], $ex['payment_status'], number_format((float)$ex['amount'], 2, '.', ''), $ex['staff_name']];
        }
        stream_csv('staff_expenses_' . date('Ymd') . '.csv', ['#', 'Date', 'Description', 'Mode', 'Amount', 'Staff'], $csv);
    } else {
        $csv = [];
        foreach ($entries as $idx => $r) {
            $csv[] = [$idx + 1, $r['sheet_date'], $r['slip_no'], $r['entry_type'], $r['party_name'], $r['hospital_ref'], trim($r['blood_group'] . ' ' . $r['component']), $r['bag_no'], (int)$r['qty'], $r['payment_status'], number_format((float)$r['billed_amount'], 2, '.', ''), number_format((float)$r['received_amount'], 2, '.', ''), number_format((float)$r['due_amount'], 2, '.', ''), $r['staff_name']];
        }
        stream_csv('staff_history_' . date('Ymd') . '.csv', ['#', 'Date', 'Slip', 'Type', 'Party', 'Hospital/Ref', 'Group/Comp', 'Bag', 'Qty', 'Status', 'Billed', 'Received', 'Due', 'Staff'], $csv);
    }
}

$centerTitle = bbms_center_title();
$shTitle = $viewMode === 'due'
    ? 'Staff Sheet Due List (اسٹاف بقایا)'
    : ($viewMode === 'expenses' ? 'Staff Sheet Expenses (اسٹاف خرچہ)' : 'Staff Sheet History & Search (اسٹاف ریکارڈ)');
$shScopeLabel = ($fromDate !== '' || $toDate !== '')
    ? (($fromDate !== '' ? format_date($fromDate) : 'Start') . ' to ' . ($toDate !== '' ? format_date($toDate) : 'Latest'))
    : 'All Dates';
$shSelector = $viewMode === 'expenses'
    ? '#shPrintHeader, #shStatsRow, #shExpenseCard'
    : ($viewMode === 'due' ? '#shPrintHeader, #shStatsRow, #shEntriesCard' : '#shPrintHeader, #shStatsRow, #shEntriesCard, #shExpenseCard');
$shFileSafe = preg_replace('/[^A-Za-z0-9_-]+/', '_', $viewMode . '_' . date('Ymd'));

$waLines = [
    '*' . $centerTitle . '*',
    strtoupper($shTitle) . ' (' . $shScopeLabel . ')',
];
if ($viewMode === 'expenses') {
    $waLines[] = 'Total Expense: ' . format_money($sumExpTotal) . ' | Cash: ' . format_money($sumExpCash) . ' | Online: ' . format_money($sumExpOnline) . ' | Due: ' . format_money($sumExpDue);
} else {
    $waLines[] = 'Entries: ' . count($entries) . ' | Billed: ' . format_money($sumBilled) . ' | Received: ' . format_money($sumRec) . ' | Due: ' . format_money($sumDue);
}
$waMsg = implode("\n", $waLines);
$waHref = 'https://wa.me/?text=' . rawurlencode($waMsg);

$page_title = $shTitle;
$page_subtitle = 'Isolated Staff Manual Register — Search, Collect Due, Manage Expenses & Export PDF';
$breadcrumbs = [['label' => 'Staff Manual Sheet', 'url' => url('pages/staff_sheet.php')], ['label' => $shTitle]];
$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<a href="' . e(url('pages/staff_sheet.php')) . '" class="btn btn-sm btn-primary fw-semibold"><i class="bi bi-arrow-left-circle me-1"></i>Back to Staff Sheet</a>'
    . '<a href="' . e(url('pages/staff_history.php?view=' . urlencode($viewMode) . '&export=csv' . ($fromDate ? '&from=' . urlencode($fromDate) : '') . ($toDate ? '&to=' . urlencode($toDate) : '') . ($qFilter !== '' ? '&q=' . urlencode($qFilter) : ''))) . '" class="btn btn-sm btn-outline-success"><i class="bi bi-file-earmark-spreadsheet me-1"></i>CSV</a>'
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark"><i class="bi bi-printer me-1"></i>Print</button>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>
<style>
@page { size: A4 landscape; margin: 7mm 8mm; }
@media print {
    html, body { font-size: 9.5px !important; background: #fff !important; color: #000 !important; -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
    .bbms-shell, .bbms-main, .bbms-content { display: block !important; margin: 0 !important; padding: 0 !important; animation: none !important; opacity: 1 !important; transform: none !important; }
    table th, table td { padding: 3px 5px !important; font-size: 9.5px !important; border-color: #000 !important; color: #000 !important; }
    .text-muted, .text-danger, .text-primary, .text-success, .text-info-emphasis { color: #000 !important; }
    .badge { border: 1px solid #000 !important; color: #000 !important; background: #fff !important; }
}
</style>

<!-- Manual Sheet Sub-Menu Bar -->
<div class="d-flex flex-wrap gap-2 mb-2 bbms-no-print">
    <a href="<?= e(url('pages/staff_sheet.php')) ?>" class="btn btn-sm btn-outline-primary fw-semibold"><i class="bi bi-journal-check me-1"></i>Manual Sheet (انٹری شیٹ)</a>
    <a href="<?= e(url('pages/staff_history.php?view=due')) ?>" class="btn btn-sm <?= $viewMode === 'due' ? 'btn-danger fw-bold' : 'btn-outline-danger fw-semibold' ?>"><i class="bi bi-exclamation-circle me-1"></i>Due List (بقایا)</a>
    <a href="<?= e(url('pages/staff_history.php?view=expenses')) ?>" class="btn btn-sm <?= $viewMode === 'expenses' ? 'btn-warning text-dark fw-bold' : 'btn-outline-warning text-dark fw-semibold' ?>"><i class="bi bi-wallet2 me-1"></i>Expense (خرچہ)</a>
    <a href="<?= e(url('pages/staff_history.php')) ?>" class="btn btn-sm <?= $viewMode === 'all' ? 'btn-dark fw-bold' : 'btn-outline-dark fw-semibold' ?>"><i class="bi bi-clock-history me-1"></i>All Entries / Search</a>
</div>

<!-- Filter Bar -->
<div class="bbms-card p-3 mb-3 bbms-no-print">
    <form method="get" class="row g-2 align-items-end">
        <?php if ($viewMode !== 'all'): ?><input type="hidden" name="view" value="<?= e($viewMode) ?>"><?php endif; ?>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">From Date</label>
            <input type="text" name="from" data-pk-date="1" value="<?= e($fromDate ? date('d/m/Y', strtotime($fromDate)) : '') ?>" class="form-control form-control-sm" placeholder="dd/mm/yyyy">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">To Date</label>
            <input type="text" name="to" data-pk-date="1" value="<?= e($toDate ? date('d/m/Y', strtotime($toDate)) : '') ?>" class="form-control form-control-sm" placeholder="dd/mm/yyyy">
        </div>
        <?php if ($viewMode !== 'expenses'): ?>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Entry Type</label>
            <select name="entry_type" class="form-select form-select-sm" data-no-search="1">
                <option value="">All Types</option>
                <?php foreach (['OUT', 'IN', 'BLEED', 'DISC', 'DUE_REC', 'SEP', 'CONS_IN'] as $tp): ?>
                <option value="<?= e($tp) ?>" <?= $typeFilter === $tp ? 'selected' : '' ?>><?= e($tp) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Status</label>
            <select name="status" class="form-select form-select-sm" data-no-search="1">
                <option value="">All</option>
                <option value="Paid" <?= $statusFilter === 'Paid' ? 'selected' : '' ?>>Paid (Cash)</option>
                <option value="Online" <?= $statusFilter === 'Online' ? 'selected' : '' ?>>Online</option>
                <option value="Due" <?= $statusFilter === 'Due' ? 'selected' : '' ?>>Due</option>
                <?php if ($viewMode !== 'expenses'): ?>
                <option value="Partial" <?= $statusFilter === 'Partial' ? 'selected' : '' ?>>Partial</option>
                <?php else: ?>
                <option value="Settled" <?= $statusFilter === 'Settled' ? 'selected' : '' ?>>Settled Later</option>
                <?php endif; ?>
            </select>
        </div>
        <div class="col-8 col-md-3">
            <label class="form-label small fw-semibold mb-1">Search</label>
            <input type="text" name="q" value="<?= e($qFilter) ?>" class="form-control form-control-sm" placeholder="Patient, Party, Bag #, Slip, Desc...">
        </div>
        <div class="col-4 col-md-1">
            <button type="submit" class="btn btn-sm btn-primary w-100 fw-semibold">Filter</button>
        </div>
    </form>
</div>

<!-- Print Header -->
<div class="bbms-card p-2 px-3 mb-2 border-dark-subtle" id="shPrintHeader">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="d-flex align-items-center gap-2">
            <?php $logoUrl = bbms_logo_url(); if ($logoUrl !== ''): ?>
            <img src="<?= e($logoUrl) ?>" alt="Logo" style="height:36px;width:auto;object-fit:contain;">
            <?php endif; ?>
            <div>
                <h6 class="fw-bold mb-0"><?= e($centerTitle) ?> &mdash; <?= e($shTitle) ?></h6>
                <div class="small text-muted">Range: <strong><?= e($shScopeLabel) ?></strong></div>
            </div>
        </div>
        <div class="small text-muted">Printed: <?= e(date('d/m/Y h:i A')) ?></div>
    </div>
</div>

<!-- Stats Row -->
<div class="row g-2 mb-3" id="shStatsRow">
    <?php if ($viewMode === 'expenses'): ?>
    <div class="col-6 col-md-3"><div class="bbms-stat-card p-2 px-3"><div class="small text-muted">Expenses Count</div><div class="fs-5 fw-bold"><?= count($expenses) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card p-2 px-3 border-danger-subtle"><div class="small text-muted">Total Expense</div><div class="fs-5 fw-bold text-danger"><?= format_money($sumExpTotal) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card p-2 px-3"><div class="small text-muted">Cash Paid</div><div class="fs-5 fw-bold"><?= format_money($sumExpCash) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card p-2 px-3"><div class="small text-muted">Online / Due</div><div class="fs-6 fw-bold">Onl: <?= format_money($sumExpOnline) ?> | Due: <?= format_money($sumExpDue) ?></div></div></div>
    <?php else: ?>
    <div class="col-6 col-md-3"><div class="bbms-stat-card p-2 px-3"><div class="small text-muted">Matching Entries</div><div class="fs-5 fw-bold"><?= count($entries) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card p-2 px-3 border-success-subtle"><div class="small text-muted">Total Received</div><div class="fs-5 fw-bold text-success"><?= format_money($sumRec) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card p-2 px-3 border-danger-subtle"><div class="small text-muted">Total Due (لینے ہیں)</div><div class="fs-5 fw-bold text-danger"><?= format_money($sumDue) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card p-2 px-3"><div class="small text-muted">Total Billed / Cash Out</div><div class="fs-6 fw-bold">Bill: <?= format_money($sumBilled) ?> | Out: <?= format_money($sumCashOut) ?></div></div></div>
    <?php endif; ?>
</div>

<?php if ($viewMode !== 'expenses'): ?>
<div class="bbms-card mb-3" id="shEntriesCard">
    <div class="bbms-card-header py-2 px-3">
        <span class="fw-bold"><?= e($viewMode === 'due' ? 'Pending Due Entries' : 'Staff Sheet Entries') ?></span>
        <span class="badge bg-dark"><?= count($entries) ?> Row(s)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered table-hover align-middle mb-0 small" id="shEntriesTable">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Date</th>
                    <th>Slip #</th>
                    <th>Type</th>
                    <th>Patient / Party / Source</th>
                    <th>Group / Bag</th>
                    <th class="text-end">Billed / Out</th>
                    <th class="text-center">Status</th>
                    <th class="text-end">Received</th>
                    <th class="text-end">Due</th>
                    <th>Staff</th>
                    <th class="text-end bbms-no-print">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($entries)): ?>
                <tr><td colspan="12" class="text-center text-muted py-3">No matching staff sheet entries found.</td></tr>
                <?php else: foreach ($entries as $idx => $r):
                    $hasDue = (float)$r['due_amount'] > 0.009;
                ?>
                <tr>
                    <td><?= $idx + 1 ?></td>
                    <td class="text-nowrap"><a href="<?= e(url('pages/staff_sheet.php?date=' . urlencode($r['sheet_date']))) ?>" class="text-decoration-none"><?= e(format_date($r['sheet_date'])) ?></a></td>
                    <td><code>#<?= e($r['slip_no']) ?></code></td>
                    <td><span class="badge bg-light text-dark border"><?= e($r['entry_type']) ?></span></td>
                    <td>
                        <div class="fw-semibold"><?= e($r['party_name']) ?></div>
                        <?php if (!empty($r['hospital_ref'])): ?><div class="text-muted" style="font-size:0.71rem;"><?= e($r['hospital_ref']) ?></div><?php endif; ?>
                    </td>
                    <td><?= e(trim(($r['blood_group'] ? format_blood_group((string)$r['blood_group']) : '') . ' ' . ($r['component'] !== '-' ? $r['component'] : '') . ((int)$r['qty'] > 0 ? ' x' . (int)$r['qty'] : '') . ($r['bag_no'] ? ' [' . $r['bag_no'] . ']' : ''))) ?: '—' ?></td>
                    <td class="text-end"><?= (float)$r['cash_out_amount'] > 0 ? '-' . format_money($r['cash_out_amount']) : format_money($r['billed_amount']) ?></td>
                    <td class="text-center"><?= e($r['payment_status']) ?></td>
                    <td class="text-end fw-semibold text-success"><?= format_money($r['received_amount']) ?></td>
                    <td class="text-end <?= $hasDue ? 'text-danger fw-bold' : 'text-muted' ?>"><?= $hasDue ? format_money($r['due_amount']) : '—' ?></td>
                    <td><?= e($r['staff_name']) ?></td>
                    <td class="text-end bbms-no-print text-nowrap">
                        <?php if ($hasDue): ?>
                        <button type="button" class="btn btn-sm btn-primary py-0 px-2 sh-btn-collect"
                                data-id="<?= (int)$r['id'] ?>"
                                data-slip="<?= e($r['slip_no']) ?>"
                                data-party="<?= e($r['party_name']) ?>"
                                data-date="<?= e(format_date($r['sheet_date'])) ?>"
                                data-due="<?= e(number_format((float)$r['due_amount'], 2, '.', '')) ?>">Collect Due</button>
                        <?php endif; ?>
                        <a href="<?= e(url('pages/staff_sheet.php?date=' . urlencode($r['sheet_date']))) ?>" class="btn btn-sm btn-outline-dark py-0 px-2">Open Sheet</a>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php if ($viewMode === 'expenses' || $viewMode === 'all'): ?>
<div class="bbms-card mb-3" id="shExpenseCard">
    <div class="bbms-card-header py-2 px-3">
        <span class="fw-bold"><i class="bi bi-wallet2 text-danger me-1"></i>Staff Sheet Expenses</span>
        <span class="badge bg-danger"><?= count($expenses) ?> Row(s)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered table-hover align-middle mb-0 small" id="shExpenseTable">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Date</th>
                    <th>Description</th>
                    <th class="text-center">Mode</th>
                    <th class="text-end">Amount</th>
                    <th>Staff</th>
                    <th class="text-end bbms-no-print">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($expenses)): ?>
                <tr><td colspan="7" class="text-center text-muted py-3">No staff sheet expenses recorded.</td></tr>
                <?php else: foreach ($expenses as $idx => $ex): ?>
                <tr>
                    <td><?= $idx + 1 ?></td>
                    <td class="text-nowrap"><a href="<?= e(url('pages/staff_sheet.php?date=' . urlencode($ex['expense_date']))) ?>" class="text-decoration-none"><?= e(format_date($ex['expense_date'])) ?></a></td>
                    <td><?= e($ex['description']) ?></td>
                    <td class="text-center"><?= e($ex['payment_status']) ?></td>
                    <td class="text-end fw-bold"><?= format_money($ex['amount']) ?></td>
                    <td><?= e($ex['staff_name']) ?></td>
                    <td class="text-end bbms-no-print">
                        <?php if (($ex['payment_status'] ?? '') === 'Due'): ?>
                        <button type="button" class="btn btn-sm btn-primary py-0 px-2 sh-btn-pay-exp"
                                data-id="<?= (int)$ex['id'] ?>"
                                data-desc="<?= e($ex['description']) ?>"
                                data-amt="<?= e(format_money($ex['amount'])) ?>">Pay Due</button>
                        <?php endif; ?>
                        <a href="<?= e(url('pages/staff_sheet.php?date=' . urlencode($ex['expense_date']))) ?>" class="btn btn-sm btn-outline-dark py-0 px-2">Open Sheet</a>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- Export / Share / Print Bar -->
<div class="mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2 bbms-no-print">
    <a href="<?= e(url('pages/staff_sheet.php')) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-arrow-left-circle me-1"></i>Back to Staff Sheet</a>
    <div class="d-flex gap-2 flex-wrap">
        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold"
                data-doc-download="1"
                data-doc-selector="<?= e($shSelector) ?>"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Staff_' . $shFileSafe . '.pdf') ?>"
                data-doc-title="<?= e($shTitle . ' - ' . $shScopeLabel) ?>">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </button>
        <a href="<?= e($waHref) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success fw-semibold"
                data-doc-whatsapp="1"
                data-wa-url="<?= e($waHref) ?>"
                data-doc-selector="<?= e($shSelector) ?>"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Staff_' . $shFileSafe . '.pdf') ?>"
                data-share-title="<?= e($shTitle . ' - ' . $shScopeLabel) ?>"
                data-share-text="<?= e($waMsg) ?>">
            <i class="bi bi-whatsapp me-1"></i>WhatsApp PDF
        </a>
        <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold"
                data-doc-share="1"
                data-doc-selector="<?= e($shSelector) ?>"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Staff_' . $shFileSafe . '.pdf') ?>"
                data-share-title="<?= e($shTitle . ' - ' . $shScopeLabel) ?>"
                data-share-text="<?= e($waMsg) ?>">
            <i class="bi bi-share me-1"></i>Share PDF
        </button>
        <button type="button" onclick="window.print()" class="btn btn-sm btn-dark fw-semibold">
            <i class="bi bi-printer me-1"></i>Print
        </button>
    </div>
</div>

<!-- Collect Due Modal -->
<div class="modal fade bbms-no-print" id="shCollectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <form method="post" action="<?= e(url('pages/staff_sheet.php')) ?>" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="collect_staff_due">
            <input type="hidden" name="entry_id" id="shColId" value="">
            <input type="hidden" name="ret_to" value="<?= $viewMode === 'due' ? 'due_list' : 'history' ?>">
            <div class="modal-header py-2 bg-primary text-white">
                <h6 class="modal-title fw-bold mb-0">Collect Staff Sheet Due</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="p-2 rounded bg-light border mb-2">
                    <div class="fw-bold" id="shColParty"></div>
                    <div class="text-muted">Slip #<span id="shColSlip"></span> &bull; <span id="shColDate"></span></div>
                </div>
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">Amount *</label>
                    <input type="number" step="0.01" min="0.01" name="collect_amount" id="shColAmt" class="form-control form-control-sm fw-bold" required>
                </div>
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">Mode</label>
                    <select name="collect_mode" class="form-select form-select-sm" data-no-search="1">
                        <option value="Paid">Cash</option>
                        <option value="Online">Online</option>
                    </select>
                </div>
                <div>
                    <label class="form-label fw-semibold mb-1">Collection Date</label>
                    <input type="text" name="collect_date" data-pk-date="1" value="<?= e(date('d/m/Y')) ?>" class="form-control form-control-sm" required>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary fw-semibold">Confirm Collect</button>
            </div>
        </form>
    </div>
</div>

<!-- Pay Due Expense Modal -->
<div class="modal fade bbms-no-print" id="shPayExpModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <form method="post" action="<?= e(url('pages/staff_sheet.php')) ?>" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="pay_staff_expense_due">
            <input type="hidden" name="expense_id" id="shPeId" value="">
            <input type="hidden" name="ret_to" value="expenses">
            <div class="modal-header py-2 bg-primary text-white">
                <h6 class="modal-title fw-bold mb-0">Pay Due Staff Expense</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="p-2 rounded bg-light border mb-2" id="shPeDesc"></div>
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">Mode</label>
                    <select name="payout_mode" class="form-select form-select-sm" data-no-search="1">
                        <option value="Paid">Cash</option>
                        <option value="Online">Online</option>
                    </select>
                </div>
                <div>
                    <label class="form-label fw-semibold mb-1">Date</label>
                    <input type="text" name="payout_date" data-pk-date="1" value="<?= e(date('d/m/Y')) ?>" class="form-control form-control-sm" required>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary fw-semibold">Confirm Payment</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener("DOMContentLoaded", function () {
    const colEl = document.getElementById("shCollectModal");
    if (colEl && window.bootstrap) {
        const colM = new bootstrap.Modal(colEl);
        document.querySelectorAll(".sh-btn-collect").forEach(function (btn) {
            btn.addEventListener("click", function () {
                document.getElementById("shColId").value = btn.dataset.id || "";
                document.getElementById("shColParty").textContent = btn.dataset.party || "";
                document.getElementById("shColSlip").textContent = btn.dataset.slip || "";
                document.getElementById("shColDate").textContent = btn.dataset.date || "";
                const a = document.getElementById("shColAmt");
                a.value = btn.dataset.due || "";
                a.max = btn.dataset.due || "";
                colM.show();
            });
        });
    }
    const peEl = document.getElementById("shPayExpModal");
    if (peEl && window.bootstrap) {
        const peM = new bootstrap.Modal(peEl);
        document.querySelectorAll(".sh-btn-pay-exp").forEach(function (btn) {
            btn.addEventListener("click", function () {
                document.getElementById("shPeId").value = btn.dataset.id || "";
                document.getElementById("shPeDesc").textContent = (btn.dataset.desc || "") + " (" + (btn.dataset.amt || "") + ")";
                peM.show();
            });
        });
    }
});
</script>
<?php include __DIR__ . '/../includes/layout_end.php'; ?>
