<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_any_perm(['laboratory.view', 'dashboard.view', 'reports.view']);

bbms_simple_defaults_ensure();
bbms_daily_report_ensure();
bbms_lab_register_ensure();

$uid = (int)current_user()['id'];
$todayStr = date('Y-m-d');
$openShift = bbms_get_open_shift();

$hasExplicitDate = !empty($_GET['date']);
$viewDate = bbms_parse_date((string)($_GET['date'] ?? ''), $todayStr) ?: $todayStr;
$scopeParam = (string)($_GET['scope'] ?? '');
$shiftIdParam = (int)($_GET['shift_id'] ?? 0);

$selectedShift = null;
if ($shiftIdParam > 0) {
    $selectedShift = db_fetch_one("SELECT * FROM daily_shift_handovers WHERE id = ?", [$shiftIdParam], 'i') ?: null;
} elseif ($scopeParam === '' && !$hasExplicitDate && $openShift !== null) {
    $selectedShift = $openShift;
}

$useShiftScope = ($selectedShift !== null && $scopeParam !== 'day');
$isClosedShiftReadOnly = ($useShiftScope && ($selectedShift['status'] ?? '') === 'Closed');
$sinceDt = $useShiftScope ? (string)$selectedShift['started_at'] : null;
$untilDt = ($useShiftScope && !empty($selectedShift['ended_at'])) ? (string)$selectedShift['ended_at'] : null;
$scopeShiftId = $useShiftScope ? (int)$selectedShift['id'] : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $retDate = trim((string)($_POST['ret_date'] ?? $viewDate));
    $retScope = trim((string)($_POST['ret_scope'] ?? ($useShiftScope ? 'shift' : 'day')));
    $retShiftId = (int)($_POST['ret_shift_id'] ?? ($scopeShiftId ?? 0));
    $backUrl = 'pages/lab_register.php?date=' . urlencode($retDate) . '&scope=' . urlencode($retScope) . ($retShiftId > 0 ? '&shift_id=' . $retShiftId : '');

    try {
        if ($action === 'add_lab_entry') {
            $slipNo = trim((string)($_POST['slip_no'] ?? ''));
            $ptName = trim((string)($_POST['patient_name'] ?? ''));
            $ptAge = trim((string)($_POST['patient_age'] ?? ''));
            $ptSex = trim((string)($_POST['patient_sex'] ?? ''));
            $ageSexLegacy = trim((string)($_POST['age_sex'] ?? ''));
            if ($ageSexLegacy !== '' && $ptAge === '' && $ptSex === '') {
                $ageSex = $ageSexLegacy;
            } else {
                $ageDisplay = ($ptAge !== '' && is_numeric($ptAge)) ? ($ptAge . ' Y') : $ptAge;
                $sexShort = match (strtolower($ptSex)) {
                    'male', 'm' => 'M',
                    'female', 'f' => 'F',
                    'other' => 'Other',
                    default => $ptSex,
                };
                if ($ageDisplay !== '' && $sexShort !== '') {
                    $ageSex = $ageDisplay . ' ' . $sexShort;
                } elseif ($ageDisplay !== '') {
                    $ageSex = $ageDisplay;
                } else {
                    $ageSex = $sexShort;
                }
            }
            $testProc = trim((string)($_POST['test_procedure'] ?? ''));
            $refBy = trim((string)($_POST['ref_by'] ?? ''));
            $drName = trim((string)($_POST['dr_name'] ?? ''));
            $payStatRaw = (string)($_POST['payment_status'] ?? 'Paid');
            $payStat = in_array($payStatRaw, ['Paid', 'Due', 'Partial', 'Online'], true) ? $payStatRaw : 'Paid';
            $receivedAmt = max(0.0, round((float)($_POST['received_amount'] ?? 0), 2));
            $dueAmt = max(0.0, round((float)($_POST['due_amount'] ?? 0), 2));
            $postedTotalFee = max(0.0, round((float)($_POST['total_fee'] ?? 0), 2));
            $shareAmt = max(0.0, round((float)($_POST['share_amount'] ?? 0), 2));
            $drShareAmt = max(0.0, round((float)($_POST['dr_share_amount'] ?? 0), 2));
            $entryDate = bbms_parse_date($retDate, $todayStr) ?: $todayStr;

            if ($ptName === '' || $testProc === '') {
                throw new RuntimeException('Patient Name and Test / Procedure are required.');
            }
            if ($payStat === 'Paid' || $payStat === 'Online') {
                $dueAmt = 0.0;
            } elseif ($payStat === 'Due') {
                $receivedAmt = 0.0;
                if ($dueAmt <= 0 && $postedTotalFee > 0) {
                    $dueAmt = $postedTotalFee;
                }
                if ($dueAmt <= 0) {
                    throw new RuntimeException('Please enter Due Amount (لینے ہیں) when Payment Status is Due.');
                }
            } else {
                if ($dueAmt <= 0 && $postedTotalFee > $receivedAmt) {
                    $dueAmt = round($postedTotalFee - $receivedAmt, 2);
                }
                if ($dueAmt <= 0 && $receivedAmt <= 0) {
                    throw new RuntimeException('Please enter Total Fee / Received / Due amount.');
                }
                if ($dueAmt <= 0) {
                    $payStat = 'Paid';
                } elseif ($receivedAmt <= 0) {
                    $payStat = 'Due';
                }
            }
            $totalFee = round($receivedAmt + $dueAmt, 2);
            if ($slipNo === '') {
                $maxRow = db_fetch_one("SELECT MAX(CAST(slip_no AS UNSIGNED)) AS mx FROM lab_test_entries WHERE is_deleted = 0 AND entry_date = ?", [$entryDate], 's');
                $slipNo = (string)(((int)($maxRow['mx'] ?? 0)) + 1);
            }

            $linkShiftId = $openShift ? (int)$openShift['id'] : null;
            $entryDt = ($entryDate === $todayStr) ? date('Y-m-d H:i:s') : ($entryDate . ' ' . date('H:i:s'));
            $id = db_insert(
                "INSERT INTO lab_test_entries
                    (entry_date, entry_datetime, shift_id, slip_no, patient_name, age_sex, test_procedure, ref_by, dr_name, payment_status, total_fee, received_amount, due_amount, share_amount, dr_share_amount, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$entryDate, $entryDt, $linkShiftId, $slipNo, $ptName, $ageSex, $testProc, $refBy, $drName, $payStat, $totalFee, $receivedAmt, $dueAmt, $shareAmt, $drShareAmt, $uid]
            );
            audit_log('LAB_ENTRY_ADDED', 'laboratory', $id, $slipNo, null, ['patient' => $ptName, 'test' => $testProc, 'received' => $receivedAmt, 'due' => $dueAmt, 'ref_share' => $shareAmt, 'dr_share' => $drShareAmt]);
            set_flash('success', "Lab entry Slip #{$slipNo} ({$ptName} — {$testProc}) added.");
        } elseif ($action === 'collect_lab_due') {
            $eid = (int)($_POST['entry_id'] ?? 0);
            $row = db_fetch_one("SELECT * FROM lab_test_entries WHERE id = ? AND is_deleted = 0", [$eid], 'i');
            if (!$row) {
                throw new RuntimeException('Lab entry not found.');
            }
            $collect = round((float)$row['due_amount'], 2);
            if ($collect <= 0.009) {
                throw new RuntimeException('No due remaining on this slip.');
            }
            $newRec = round((float)$row['received_amount'] + $collect, 2);
            db_exec(
                "UPDATE lab_test_entries SET received_amount = ?, due_amount = 0.00, payment_status = 'Paid' WHERE id = ?",
                [$newRec, $eid],
                'di'
            );
            audit_log('LAB_DUE_COLLECTED', 'laboratory', $eid, (string)$row['slip_no'], null, ['collected' => $collect]);
            set_flash('success', "Collected " . format_money($collect) . " due for Slip #{$row['slip_no']} ({$row['patient_name']}).");
        } elseif ($action === 'mark_share_paid') {
            $eid = (int)($_POST['entry_id'] ?? 0);
            $row = db_fetch_one("SELECT * FROM lab_test_entries WHERE id = ? AND is_deleted = 0", [$eid], 'i');
            if (!$row) {
                throw new RuntimeException('Lab entry not found.');
            }
            db_exec("UPDATE lab_test_entries SET share_paid = 1 WHERE id = ?", [$eid], 'i');
            audit_log('LAB_SHARE_PAID', 'laboratory', $eid, (string)$row['slip_no'], null, ['ref_share' => (float)$row['share_amount']]);
            set_flash('success', "Ref By Share (" . format_money($row['share_amount']) . ") marked Paid & deducted from Cash for Slip #{$row['slip_no']}.");
        } elseif ($action === 'mark_dr_share_paid') {
            $eid = (int)($_POST['entry_id'] ?? 0);
            $row = db_fetch_one("SELECT * FROM lab_test_entries WHERE id = ? AND is_deleted = 0", [$eid], 'i');
            if (!$row) {
                throw new RuntimeException('Lab entry not found.');
            }
            db_exec("UPDATE lab_test_entries SET dr_share_paid = 1 WHERE id = ?", [$eid], 'i');
            audit_log('LAB_DR_SHARE_PAID', 'laboratory', $eid, (string)$row['slip_no'], null, ['dr_share' => (float)($row['dr_share_amount'] ?? 0)]);
            set_flash('success', "Doctor Share (" . format_money($row['dr_share_amount'] ?? 0) . ") marked Paid & deducted from Cash for Slip #{$row['slip_no']}.");
        } elseif ($action === 'void_lab_entry') {
            $eid = (int)($_POST['entry_id'] ?? 0);
            db_exec("UPDATE lab_test_entries SET is_deleted = 1 WHERE id = ?", [$eid], 'i');
            audit_log('LAB_ENTRY_VOIDED', 'laboratory', $eid, '');
            set_flash('info', 'Lab entry removed from register.');
        } elseif ($action === 'add_lab_expense') {
            $desc = trim((string)($_POST['expense_desc'] ?? ''));
            $amt = round((float)($_POST['expense_amount'] ?? 0), 2);
            $expStatusRaw = (string)($_POST['expense_status'] ?? 'Paid');
            $payStat = in_array($expStatusRaw, ['Paid', 'Due', 'Online'], true) ? $expStatusRaw : 'Paid';
            $expDate = bbms_parse_date($retDate, $todayStr) ?: $todayStr;
            if ($desc === '') {
                throw new RuntimeException('Please enter Lab Expense description.');
            }
            if ($amt <= 0) {
                throw new RuntimeException('Please enter Lab Expense amount greater than 0.');
            }
            $linkShiftId = $openShift ? (int)$openShift['id'] : null;
            $expDt = ($expDate === $todayStr) ? date('Y-m-d H:i:s') : ($expDate . ' ' . date('H:i:s'));
            $expId = db_insert(
                "INSERT INTO lab_expenses (expense_date, expense_datetime, shift_id, description, amount, payment_status, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)",
                [$expDate, $expDt, $linkShiftId, $desc, $amt, $payStat, $uid]
            );
            audit_log('LAB_EXPENSE_ADDED', 'laboratory', $expId, $desc, null, ['amount' => $amt, 'status' => $payStat]);
            set_flash('success', "Lab Expense added ({$desc}: " . format_money($amt) . " [{$payStat}]).");
        } elseif ($action === 'mark_lab_expense_paid') {
            $expId = (int)($_POST['expense_id'] ?? 0);
            db_exec("UPDATE lab_expenses SET payment_status = 'Paid' WHERE id = ? AND is_deleted = 0", [$expId], 'i');
            set_flash('success', 'Lab Expense marked Paid.');
        } elseif ($action === 'void_lab_expense') {
            $expId = (int)($_POST['expense_id'] ?? 0);
            db_exec("UPDATE lab_expenses SET is_deleted = 1 WHERE id = ?", [$expId], 'i');
            set_flash('info', 'Lab Expense removed.');
        }
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
    }
    redirect($backUrl);
}

$labData = bbms_lab_get_summary($viewDate, $sinceDt, $untilDt, $scopeShiftId);
$entries = $labData['entries'];
$labExpenses = $labData['expenses'];
$lt = $labData['totals'];
$nextSlipNo = $labData['next_slip_no'];

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $csvRows = [];
    foreach ($entries as $r) {
        $csvRows[] = [
            $r['slip_no'],
            $r['patient_name'],
            $r['age_sex'],
            $r['test_procedure'],
            $r['ref_by'],
            $r['dr_name'],
            $r['payment_status'],
            number_format((float)$r['due_amount'], 2, '.', ''),
            number_format((float)$r['share_amount'], 2, '.', ''),
            number_format((float)($r['dr_share_amount'] ?? 0), 2, '.', ''),
            number_format((float)$r['received_amount'], 2, '.', ''),
        ];
    }
    stream_csv(
        'lab_register_' . $viewDate . '.csv',
        ['Slip No', 'Pt Name', 'Age/Sex', 'Test / Procedure', 'Ref By', 'DR Name', 'Paid/Due', 'Due (Lenay Hain)', 'Ref Share (Denay Hain)', 'Doctor Share (Denay Hain)', 'Received Amount'],
        $csvRows
    );
}

$testPresets = [
    'CBC',
    'Blood Grouping & Rh',
    'Cross Match',
    'HBsAg (ICT)',
    'Anti-HCV (ICT)',
    'HIV (ICT)',
    'Malaria (MP)',
    'Syphilis (VDRL)',
    'Dengue NS1 / IgG / IgM',
    'Typhidot',
    'LFTs',
    'RFTs',
    'Blood Sugar (BSR / BSF)',
    'Urine C/E',
    'CRP',
    'PT / APTT',
];

$mainSheetUrl = 'pages/daily_report.php';
if ($useShiftScope && $scopeShiftId > 0) {
    $mainSheetUrl .= '?scope=shift&shift_id=' . $scopeShiftId;
} elseif ($hasExplicitDate || !$openShift) {
    $mainSheetUrl .= '?scope=day&date=' . urlencode($viewDate);
}

$page_title = 'Lab Register & Cash Sheet (لیب رجسٹر)';
$page_subtitle = 'Slip No, Pt Name, Age/Sex, Test/Procedure, Ref By, DR Name, Paid/Due/Online, Share, Received Amount, Lab Expense & Final Amount';
$breadcrumbs = [['label' => 'Laboratory', 'url' => url('pages/laboratory.php')], ['label' => 'Lab Register & Cash Sheet']];
$labFileSafe = preg_replace('/[^A-Za-z0-9_-]+/', '_', $viewDate);
$waLabLines = [
    '*' . setting('report_center_title', setting('blood_bank_name', 'LIFE LINE BLOOD BANK')) . '*',
    'LAB REGISTER & CASH SHEET (' . format_date($viewDate) . ')',
    'Entries: ' . count($entries) . ' | Cash Received: ' . format_money($lt['cash_received']) . (($lt['online_received'] ?? 0) > 0 ? ' | Online: ' . format_money($lt['online_received']) : ''),
    'Lab Expense: ' . format_money($lt['expense_total']) . ' | Ref Share: ' . format_money($lt['share_total']) . ' | Dr Share: ' . format_money($lt['dr_share_total'] ?? 0) . ' | Due: ' . format_money($lt['due_amount']),
    'Final Amount (Cash in Hand): ' . format_money($lt['final_amount']),
];
if (!empty($entries)) {
    $waLabLines[] = '--- Recent Entries ---';
    foreach (array_slice($entries, 0, 8) as $er) {
        $waLabLines[] = '#' . $er['slip_no'] . ' ' . $er['patient_name'] . ' (' . $er['test_procedure'] . ') - ' . $er['payment_status'] . ' ' . format_money($er['received_amount']);
    }
}
$waLabMsg = implode("\n", $waLabLines);
$waLabHref = 'https://wa.me/?text=' . rawurlencode($waLabMsg);

$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<a href="' . e(url($mainSheetUrl)) . '" class="btn btn-sm btn-outline-dark"><i class="bi bi-arrow-left-circle me-1"></i>Main Shift Sheet</a>'
    . '<a href="' . e(url('pages/lab_history.php')) . '" class="btn btn-sm btn-outline-primary fw-semibold" id="btnLabHistoryTop"><i class="bi bi-clock-history me-1"></i>History / Search</a>'
    . '<a href="' . e(url('pages/lab_register.php?date=' . urlencode($viewDate) . '&scope=' . ($useShiftScope ? 'shift' : 'day') . ($scopeShiftId ? '&shift_id=' . $scopeShiftId : '') . '&export=csv')) . '" class="btn btn-sm btn-outline-success"><i class="bi bi-file-earmark-spreadsheet me-1"></i>CSV</a>'
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark"><i class="bi bi-printer me-1"></i>Print Lab Sheet</button>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>
<style>
@page { size: A4 landscape; margin: 7mm 8mm; }
@media print {
    html, body { font-size: 10px !important; background: #fff !important; }
    .bbms-shell, .bbms-main, .bbms-content { display: block !important; margin: 0 !important; padding: 0 !important; animation: none !important; opacity: 1 !important; transform: none !important; }
    #lrSheetTable th, #lrSheetTable td { padding: 3px 5px !important; font-size: 10px !important; border-color: #666 !important; }
    #lrExpenseTable th, #lrExpenseTable td { padding: 3px 5px !important; font-size: 10px !important; border-color: #666 !important; }
    .bbms-card { margin-bottom: 6px !important; box-shadow: none !important; }
}
</style>

<!-- Date / Shift Filter Bar -->
<div class="bbms-card p-3 mb-3 bbms-no-print">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="d-flex align-items-center flex-wrap gap-2">
            <?php if ($useShiftScope): ?>
                <span class="badge bg-primary"><?= $isClosedShiftReadOnly ? 'CLOSED SHIFT' : 'ACTIVE SHIFT' ?>: <?= e($selectedShift['shift_code']) ?></span>
                <span class="small fw-semibold"><?= e($selectedShift['staff_name']) ?> (<?= e(format_datetime($selectedShift['started_at'])) ?>)</span>
                <a href="<?= e(url('pages/lab_register.php?scope=day&date=' . urlencode($viewDate))) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2">View Full Day</a>
            <?php else: ?>
                <span class="badge bg-dark">DATE VIEW: <?= e(format_date($viewDate)) ?></span>
                <?php if ($openShift): ?>
                <a href="<?= e(url('pages/lab_register.php')) ?>" class="btn btn-sm btn-outline-primary py-0 px-2">Back to Active Shift (<?= e($openShift['shift_code']) ?>)</a>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <form method="get" class="d-flex gap-2 align-items-center">
            <input type="hidden" name="scope" value="day">
            <input type="text" name="date" data-pk-date="1" class="form-control form-control-sm" style="width:130px;" value="<?= e(date('d/m/Y', strtotime($viewDate))) ?>" placeholder="DD/MM/YYYY">
            <button type="submit" class="btn btn-sm btn-blood">Go</button>
        </form>
    </div>
</div>

<!-- Print Header -->
<div class="d-none d-print-block mb-2 border-bottom pb-1" id="lrPrintHeader">
    <div class="d-flex justify-content-between align-items-end">
        <div>
            <h5 class="mb-0 fw-bold"><?= e(setting('report_center_title', setting('blood_bank_name', 'PRBC Blood Bank'))) ?> — Daily Lab Register Sheet</h5>
            <div class="small text-muted">
                Date: <strong><?= e(format_date($viewDate)) ?></strong>
                <?php if ($useShiftScope): ?> &bull; Shift: <strong><?= e($selectedShift['shift_code']) ?> (<?= e($selectedShift['staff_name']) ?>)</strong><?php endif; ?>
            </div>
        </div>
        <div class="small text-muted">Printed: <?= e(date('d/m/Y h:i A')) ?></div>
    </div>
</div>

<?php if (!$isClosedShiftReadOnly): ?>
<!-- Quick Add Lab Test Entry -->
<div class="bbms-card p-3 mb-3 border border-primary-subtle bbms-no-print">
    <div class="fw-bold small text-primary mb-2"><i class="bi bi-plus-circle-fill me-1"></i>Add Lab Test / Procedure Entry (نیا لیب ٹیسٹ درج کریں)</div>
    <form method="post" class="row g-2 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_lab_entry">
        <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
        <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
        <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">

        <div class="col-4 col-md-1">
            <label class="form-label small fw-semibold mb-1">Slip No</label>
            <input type="text" name="slip_no" class="form-control form-control-sm fw-bold" value="<?= e($nextSlipNo) ?>" required>
        </div>
        <div class="col-8 col-md-3">
            <label class="form-label small fw-semibold mb-1">Pt Name *</label>
            <input type="text" name="patient_name" class="form-control form-control-sm" placeholder="Patient Full Name *" required>
        </div>
        <div class="col-5 col-md-1">
            <label class="form-label small fw-semibold mb-1" for="lrPtAge">Age</label>
            <input type="text" inputmode="numeric" name="patient_age" id="lrPtAge" class="form-control form-control-sm" value="" placeholder="Age">
        </div>
        <div class="col-7 col-md-2">
            <label class="form-label small fw-semibold mb-1" for="lrPtSex">Sex</label>
            <select name="patient_sex" id="lrPtSex" class="form-select form-select-sm" data-no-search="1">
                <option value="">-- Select --</option>
                <option value="Male">Male</option>
                <option value="Female">Female</option>
                <option value="Other">Other</option>
            </select>
        </div>
        <div class="col-7 col-md-3">
            <label class="form-label small fw-semibold mb-1">Test / Procedure *</label>
            <input type="text" name="test_procedure" list="lrTestPresets" class="form-control form-control-sm" placeholder="e.g. CBC, LFTs, Grouping *" required>
            <datalist id="lrTestPresets">
                <?php foreach ($testPresets as $tp): ?><option value="<?= e($tp) ?>"><?php endforeach; ?>
            </datalist>
        </div>
        <div class="col-5 col-md-2">
            <label class="form-label small fw-semibold mb-1">Ref By</label>
            <input type="text" name="ref_by" class="form-control form-control-sm" placeholder="Self / Referral">
        </div>

        <div class="col-6 col-md-3">
            <label class="form-label small fw-semibold mb-1">DR Name</label>
            <input type="text" name="dr_name" class="form-control form-control-sm" placeholder="Doctor Name (optional)">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Paid / Due</label>
            <select name="payment_status" id="lrPayStatus" class="form-select form-select-sm" data-no-search="1">
                <option value="Paid">Paid (نقد)</option>
                <option value="Due">Due (لینے ہیں)</option>
                <option value="Online">Online (آن لائن)</option>
                <option value="Partial">Partial (کچھ نقد + کچھ بقایا)</option>
            </select>
        </div>
        <div class="col-6 col-md-2 d-none" id="lrTotalWrap">
            <label class="form-label small fw-semibold text-dark mb-1">Total Fee * (کل فیس)</label>
            <input type="number" step="0.01" min="0" name="total_fee" id="lrTotalFee" class="form-control form-control-sm fw-bold border-dark-subtle" placeholder="e.g. 2000">
        </div>
        <div class="col-6 col-md-2" id="lrRecWrap">
            <label class="form-label small fw-semibold mb-1">Received Amt *</label>
            <input type="number" step="0.01" min="0" name="received_amount" id="lrRecAmt" class="form-control form-control-sm fw-bold" placeholder="0">
        </div>
        <div class="col-6 col-md-2 d-none" id="lrDueWrap">
            <label class="form-label small fw-semibold text-primary mb-1">Due Amt (لینے ہیں) *</label>
            <input type="number" step="0.01" min="0" name="due_amount" id="lrDueAmt" class="form-control form-control-sm fw-bold border-primary" placeholder="0">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Share (Ref By — دینے ہیں)</label>
            <input type="number" step="0.01" min="0" name="share_amount" class="form-control form-control-sm" value="0">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Doctor Share (ڈاکٹر شیئر)</label>
            <input type="number" step="0.01" min="0" name="dr_share_amount" class="form-control form-control-sm" value="0">
        </div>
        <div class="col-12 col-md-3 ms-auto">
            <button type="submit" class="btn btn-sm btn-primary w-100 fw-semibold"><i class="bi bi-check2-circle me-1"></i>Add to Lab Sheet</button>
        </div>
    </form>
</div>
<?php endif; ?>

<!-- Main Lab Sheet Table (Mirrors Handwritten Register Columns) -->
<div class="bbms-card mb-3" id="lrMainSheetCard">
    <div class="bbms-card-header bg-light fw-bold">
        <span><i class="bi bi-table text-primary me-2"></i>Lab Tests &amp; Procedures Sheet (<?= count($entries) ?> Entries)</span>
        <div class="d-flex align-items-center gap-2">
            <a href="<?= e(url('pages/lab_history.php')) ?>" class="btn btn-sm btn-outline-primary py-0 px-2 bbms-no-print" id="btnLabHistoryCard"><i class="bi bi-clock-history me-1"></i>History</a>
            <span class="badge bg-primary-subtle text-primary">Received: <?= format_money($lt['received_amount']) ?></span>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered table-hover align-middle mb-0 small" id="lrSheetTable">
            <thead class="table-light text-center">
                <tr>
                    <th style="width:65px;">Slip No</th>
                    <th class="text-start">Pt Name</th>
                    <th>Age / Sex</th>
                    <th class="text-start">Test / Procedure</th>
                    <th class="text-start">Ref By</th>
                    <th class="text-start">DR Name</th>
                    <th class="text-end">Total Fee</th>
                    <th>Paid / Due</th>
                    <th class="text-end">Share (Ref)</th>
                    <th class="text-end">Dr Share</th>
                    <th class="text-end">Received Amount</th>
                    <?php if (!$isClosedShiftReadOnly): ?><th class="bbms-no-print" style="width:145px;">Action</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($entries as $r):
                    $hasDue = (float)$r['due_amount'] > 0.009;
                    $hasUnpaidShare = (float)$r['share_amount'] > 0.009 && empty($r['share_paid']);
                    $drShareVal = (float)($r['dr_share_amount'] ?? 0);
                    $hasUnpaidDrShare = $drShareVal > 0.009 && empty($r['dr_share_paid']);
                ?>
                <tr>
                    <td class="text-center fw-bold"><code><?= e($r['slip_no']) ?></code></td>
                    <td class="fw-semibold"><?= e($r['patient_name']) ?></td>
                    <td class="text-center text-muted"><?= e($r['age_sex'] ?: '—') ?></td>
                    <td><?= e($r['test_procedure']) ?></td>
                    <td><?= e($r['ref_by'] ?: '—') ?></td>
                    <td><?= e($r['dr_name'] ?: '—') ?></td>
                    <td class="text-end fw-semibold"><?= format_money(((float)$r['total_fee'] > 0) ? (float)$r['total_fee'] : ((float)$r['received_amount'] + (float)$r['due_amount'])) ?></td>
                    <td class="text-center">
                        <?php if ($r['payment_status'] === 'Paid'): ?>
                            <span class="badge bg-success-subtle text-success">Paid</span>
                        <?php elseif ($r['payment_status'] === 'Online'): ?>
                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Online</span>
                        <?php elseif ($r['payment_status'] === 'Due'): ?>
                            <span class="badge bg-primary-subtle text-primary">Due (<?= format_money($r['due_amount']) ?>)</span>
                        <?php else: ?>
                            <span class="badge bg-warning-subtle text-dark border border-warning-subtle">Partial &bull; Due: <?= format_money($r['due_amount']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end <?= $hasUnpaidShare ? 'text-danger fw-semibold' : 'text-muted' ?>">
                        <?= (float)$r['share_amount'] > 0 ? format_money($r['share_amount']) . (!empty($r['share_paid']) ? ' ✓' : '') : '—' ?>
                    </td>
                    <td class="text-end <?= $hasUnpaidDrShare ? 'text-danger fw-semibold' : 'text-muted' ?>">
                        <?= $drShareVal > 0 ? format_money($drShareVal) . (!empty($r['dr_share_paid']) ? ' ✓' : '') : '—' ?>
                    </td>
                    <td class="text-end fw-bold text-success"><?= format_money($r['received_amount']) ?></td>
                    <?php if (!$isClosedShiftReadOnly): ?>
                    <td class="text-end bbms-no-print">
                        <div class="d-inline-flex gap-1 align-items-center flex-wrap justify-content-end">
                            <?php if ($hasDue): ?>
                            <form method="post" class="d-inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="collect_lab_due">
                                <input type="hidden" name="entry_id" value="<?= (int)$r['id'] ?>">
                                <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                                <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
                                <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-primary py-0 px-1" title="Collect Due"><i class="bi bi-cash"></i></button>
                            </form>
                            <?php endif; ?>
                            <?php if ($hasUnpaidShare): ?>
                            <form method="post" class="d-inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="mark_share_paid">
                                <input type="hidden" name="entry_id" value="<?= (int)$r['id'] ?>">
                                <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                                <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
                                <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 text-nowrap" title="Mark Ref By Share Paid">Pay Ref</button>
                            </form>
                            <?php endif; ?>
                            <?php if ($hasUnpaidDrShare): ?>
                            <form method="post" class="d-inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="mark_dr_share_paid">
                                <input type="hidden" name="entry_id" value="<?= (int)$r['id'] ?>">
                                <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                                <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
                                <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-warning text-dark py-0 px-1 text-nowrap" title="Mark Doctor Share Paid">Pay Dr</button>
                            </form>
                            <?php endif; ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('Remove this lab entry?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="void_lab_entry">
                                <input type="hidden" name="entry_id" value="<?= (int)$r['id'] ?>">
                                <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                                <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
                                <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-1" title="Delete"><i class="bi bi-x"></i></button>
                            </form>
                        </div>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($entries)): ?>
                <tr><td colspan="<?= $isClosedShiftReadOnly ? 11 : 12 ?>" class="text-center text-muted py-4">No lab entries recorded for this period yet.</td></tr>
                <?php endif; ?>
            </tbody>
            <tfoot class="table-light fw-bold">
                <tr>
                    <td colspan="6" class="text-end">Totals:</td>
                    <td class="text-end"><?= format_money($lt['total_fee']) ?></td>
                    <td class="text-center text-primary">Due: <?= format_money($lt['due_amount']) ?></td>
                    <td class="text-end text-danger"><?= format_money($lt['share_total']) ?></td>
                    <td class="text-end text-danger"><?= format_money($lt['dr_share_total'] ?? 0) ?></td>
                    <td class="text-end text-success"><?= format_money($lt['received_amount']) ?></td>
                    <?php if (!$isClosedShiftReadOnly): ?><td class="bbms-no-print"></td><?php endif; ?>
                </tr>
            </tfoot>
        </table>
    </div>
</div>

<!-- Bottom Section: Lab Expense + Paid/Due (دینے ہیں / لینے ہیں) + Final Amount -->
<div class="row g-3" id="lrBottomSummaryRow">
    <div class="col-lg-7">
        <div class="bbms-card h-100">
            <div class="bbms-card-header py-2">
                <span><i class="bi bi-receipt-cutoff text-warning me-2"></i>Lab Expense (لیب خرچہ)</span>
                <span class="badge bg-danger-subtle text-danger"><?= format_money($lt['expense_total']) ?></span>
            </div>
            <div class="p-3">
                <?php if (!$isClosedShiftReadOnly): ?>
                <form method="post" class="row g-2 align-items-end mb-3 bbms-no-print">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_lab_expense">
                    <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                    <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
                    <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
                    <div class="col-12 col-md-5">
                        <label class="form-label small fw-semibold mb-1">Expense *</label>
                        <input type="text" name="expense_desc" class="form-control form-control-sm" placeholder="e.g. Outside Lab, Slides, EDTA..." required>
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label small fw-semibold mb-1">Amount (PKR) *</label>
                        <input type="number" step="0.01" min="1" name="expense_amount" class="form-control form-control-sm" placeholder="0" required>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Paid / Due</label>
                        <select name="expense_status" class="form-select form-select-sm" data-no-search="1">
                            <option value="Paid">Paid</option>
                            <option value="Due">Due (دینے ہیں)</option>
                            <option value="Online">Online</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-2">
                        <button type="submit" class="btn btn-sm btn-warning text-dark fw-semibold w-100">Add</button>
                    </div>
                </form>
                <?php endif; ?>

                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle mb-0 small" id="lrExpenseTable">
                        <thead class="table-light">
                            <tr>
                                <th>Expense</th>
                                <th class="text-center">Paid / Due</th>
                                <th class="text-end">Amount</th>
                                <?php if (!$isClosedShiftReadOnly): ?><th class="bbms-no-print text-end" style="width:95px;">Action</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($labExpenses as $le): ?>
                            <tr>
                                <td class="fw-semibold"><?= e($le['description']) ?></td>
                                <td class="text-center">
                                    <?php if ($le['payment_status'] === 'Due'): ?>
                                    <span class="badge bg-danger-subtle text-danger">Due (دینے ہیں)</span>
                                    <?php elseif ($le['payment_status'] === 'Online'): ?>
                                    <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Online</span>
                                    <?php else: ?>
                                    <span class="badge bg-success-subtle text-success">Paid</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end fw-bold text-danger"><?= format_money($le['amount']) ?></td>
                                <?php if (!$isClosedShiftReadOnly): ?>
                                <td class="text-end bbms-no-print">
                                    <?php if ($le['payment_status'] === 'Due'): ?>
                                    <form method="post" class="d-inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="mark_lab_expense_paid">
                                        <input type="hidden" name="expense_id" value="<?= (int)$le['id'] ?>">
                                        <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                                        <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
                                        <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-success py-0 px-1" title="Mark Paid">Paid</button>
                                    </form>
                                    <?php endif; ?>
                                    <form method="post" class="d-inline" onsubmit="return confirm('Remove this lab expense?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="void_lab_expense">
                                        <input type="hidden" name="expense_id" value="<?= (int)$le['id'] ?>">
                                        <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                                        <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
                                        <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-1" title="Delete"><i class="bi bi-x"></i></button>
                                    </form>
                                </td>
                                <?php endif; ?>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($labExpenses)): ?>
                            <tr><td colspan="<?= $isClosedShiftReadOnly ? 3 : 4 ?>" class="text-center text-muted py-3">No lab expenses recorded.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="bbms-card h-100 border-dark-subtle">
            <div class="bbms-card-header py-2 bg-light fw-bold">
                <span><i class="bi bi-calculator me-2"></i>Paid / Due &amp; Final Amount Summary</span>
            </div>
            <div class="p-3">
                <div class="row g-2 mb-3 text-center">
                    <div class="col-6">
                        <div class="border rounded p-2 bg-danger-subtle bg-opacity-25">
                            <div class="small fw-bold text-danger">دینے ہیں (Payable Due)</div>
                            <div class="fs-5 fw-bold text-danger"><?= format_money($lt['total_denay_hain']) ?></div>
                            <div class="text-muted" style="font-size:0.72rem;">Unpaid Ref/Dr Shares + Due Exp</div>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="border rounded p-2 bg-primary-subtle bg-opacity-25">
                            <div class="small fw-bold text-primary">لینے ہیں (Receivable Due)</div>
                            <div class="fs-5 fw-bold text-primary"><?= format_money($lt['total_lenay_hain']) ?></div>
                            <div class="text-muted" style="font-size:0.72rem;">Patient Test Dues</div>
                        </div>
                    </div>
                </div>

                <table class="table table-sm mb-2 small">
                    <tr>
                        <td class="text-muted">Cash Received (نقد)</td>
                        <td class="text-end fw-bold text-success">+ <?= format_money($lt['cash_received']) ?></td>
                    </tr>
                    <?php if (($lt['online_received'] ?? 0) > 0 || ($lt['expense_online'] ?? 0) > 0): ?>
                    <tr>
                        <td class="text-muted">Online Received (آن لائن)</td>
                        <td class="text-end fw-bold text-info-emphasis">+ <?= format_money($lt['online_received']) ?></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <td class="text-muted">Lab Expense (Cash)</td>
                        <td class="text-end fw-semibold text-danger">- <?= format_money($lt['expense_paid']) ?></td>
                    </tr>
                    <?php if (($lt['expense_online'] ?? 0) > 0): ?>
                    <tr>
                        <td class="text-muted">Lab Expense (Online)</td>
                        <td class="text-end fw-semibold text-info-emphasis">- <?= format_money($lt['expense_online']) ?></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <td class="text-muted">Ref By Share (Paid)</td>
                        <td class="text-end fw-semibold text-danger">- <?= format_money($lt['share_paid']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Doctor Share (Paid)</td>
                        <td class="text-end fw-semibold text-danger">- <?= format_money($lt['dr_share_paid'] ?? 0) ?></td>
                    </tr>
                    <tr class="table-success border-top border-2">
                        <th class="fs-6">Final Amount (Cash in Hand)</th>
                        <th class="text-end fs-5 text-dark"><?= format_money($lt['final_amount']) ?></th>
                    </tr>
                    <?php if (($lt['online_received'] ?? 0) > 0 || ($lt['expense_online'] ?? 0) > 0): ?>
                    <tr class="table-light">
                        <td class="small fw-semibold text-info-emphasis">Online Balance (آن لائن نیٹ)</td>
                        <td class="text-end fw-bold text-info-emphasis"><?= format_money($lt['online_net']) ?></td>
                    </tr>
                    <?php endif; ?>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- One-Click Return to Main Daily Stock & Shift Sheet + Download / WhatsApp / Share / Print -->
<div class="mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2 bbms-no-print" id="lrBackMainFooter">
    <a href="<?= e(url($mainSheetUrl)) ?>" class="btn btn-dark fw-semibold">
        <i class="bi bi-arrow-left-circle me-1"></i>Go to Main Sheet (Daily Stock &amp; Shift Report)
    </a>
    <div class="d-flex gap-2 flex-wrap">
        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" id="btnDownloadLab"
                data-doc-download="1"
                data-doc-selector="#lrPrintHeader, #lrMainSheetCard, #lrBottomSummaryRow"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Lab_Sheet_' . $labFileSafe . '.pdf') ?>"
                data-doc-title="<?= e('Lab Register & Cash Sheet - ' . format_date($viewDate)) ?>">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </button>
        <a href="<?= e($waLabHref) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success fw-semibold" id="btnWaLab"
                data-doc-whatsapp="1"
                data-wa-url="<?= e($waLabHref) ?>"
                data-doc-selector="#lrPrintHeader, #lrMainSheetCard, #lrBottomSummaryRow"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Lab_Sheet_' . $labFileSafe . '.pdf') ?>"
                data-share-title="<?= e('Lab Register & Cash Sheet - ' . format_date($viewDate)) ?>"
                data-share-text="<?= e($waLabMsg) ?>">
            <i class="bi bi-whatsapp me-1"></i>WhatsApp PDF
        </a>
        <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold" id="btnShareLab"
                data-doc-share="1"
                data-doc-selector="#lrPrintHeader, #lrMainSheetCard, #lrBottomSummaryRow"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Lab_Sheet_' . $labFileSafe . '.pdf') ?>"
                data-share-title="<?= e('Lab Register & Cash Sheet - ' . format_date($viewDate)) ?>"
                data-share-text="<?= e($waLabMsg) ?>">
            <i class="bi bi-share me-1"></i>Share PDF
        </button>
        <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-dark fw-semibold">
            <i class="bi bi-printer me-1"></i>Print Lab Sheet
        </button>
    </div>
</div>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const paySel = document.getElementById("lrPayStatus");
    const totalWrap = document.getElementById("lrTotalWrap");
    const recWrap = document.getElementById("lrRecWrap");
    const dueWrap = document.getElementById("lrDueWrap");
    const totalIn = document.getElementById("lrTotalFee");
    const recIn = document.getElementById("lrRecAmt");
    const dueIn = document.getElementById("lrDueAmt");
    if (paySel && recWrap && dueWrap) {
        function syncPay() {
            const v = paySel.value;
            if (v === "Paid" || v === "Online") {
                if (totalWrap) totalWrap.classList.add("d-none");
                recWrap.classList.remove("d-none");
                dueWrap.classList.add("d-none");
                if (totalIn) { totalIn.required = false; totalIn.value = ""; }
                if (recIn) recIn.required = true;
                if (dueIn) { dueIn.required = false; dueIn.value = ""; }
            } else if (v === "Due") {
                if (totalWrap) totalWrap.classList.add("d-none");
                recWrap.classList.add("d-none");
                dueWrap.classList.remove("d-none");
                if (totalIn) { totalIn.required = false; totalIn.value = ""; }
                if (recIn) { recIn.required = false; recIn.value = "0"; }
                if (dueIn) dueIn.required = true;
            } else {
                if (totalWrap) totalWrap.classList.remove("d-none");
                recWrap.classList.remove("d-none");
                dueWrap.classList.remove("d-none");
                if (totalIn) totalIn.required = true;
                if (recIn) recIn.required = true;
                if (dueIn) dueIn.required = true;
                const tVal = parseFloat(totalIn ? totalIn.value : "") || 0;
                const rVal = parseFloat(recIn ? recIn.value : "") || 0;
                const dVal = parseFloat(dueIn ? dueIn.value : "") || 0;
                if (tVal <= 0 && (rVal > 0 || dVal > 0) && totalIn) {
                    totalIn.value = (rVal + dVal).toFixed(2).replace(/\.00$/, "");
                }
            }
        }
        function recalcFromTotalOrRec() {
            if (paySel.value !== "Partial" || !totalIn || !recIn || !dueIn) return;
            const tot = parseFloat(totalIn.value);
            const rec = parseFloat(recIn.value);
            if (!isNaN(tot) && tot >= 0) {
                const r = isNaN(rec) ? 0 : rec;
                const rem = Math.max(0, tot - r);
                dueIn.value = (Math.round(rem * 100) / 100).toString();
            }
        }
        function recalcFromDue() {
            if (paySel.value !== "Partial" || !totalIn || !recIn || !dueIn) return;
            const rec = parseFloat(recIn.value);
            const due = parseFloat(dueIn.value);
            const r = isNaN(rec) ? 0 : rec;
            const d = isNaN(due) ? 0 : due;
            totalIn.value = (Math.round((r + d) * 100) / 100).toString();
        }
        if (totalIn) totalIn.addEventListener("input", recalcFromTotalOrRec);
        if (recIn) recIn.addEventListener("input", recalcFromTotalOrRec);
        if (dueIn) dueIn.addEventListener("input", recalcFromDue);
        paySel.addEventListener("change", syncPay);
        syncPay();
    }
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
