<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_any_perm(['reports.view', 'inventory.view', 'issues.view']);

bbms_simple_defaults_ensure();
bbms_daily_report_ensure();
bbms_consumables_ensure();

$uid = (int)current_user()['id'];
$currentUserName = (string)(current_user()['full_name'] ?? 'Counter Staff');
$canManageShifts = has_any_perm(['settings.view', 'users.view']);

// Printable Owner Cash Handover Proof Slip (?owner_slip=ID)
if (!empty($_GET['owner_slip'])) {
    $slipId = (int)$_GET['owner_slip'];
    $slip = db_fetch_one("SELECT * FROM owner_cash_handovers WHERE id = ? AND status = 'Deposited'", [$slipId], 'i');
    if (!$slip) {
        set_flash('danger', 'Handover slip not found.');
        redirect('pages/daily_report.php');
    }
    $isVer = !empty($slip['verified_at']);
    $titleCenter = bbms_center_title();
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Cash Handover Slip <?= e($slip['handover_code']) ?></title>
<style>
body { font-family: Arial, sans-serif; color: #111; padding: 18px; }
.slip-box { max-width: 560px; margin: 0 auto; border: 2px solid #222; padding: 16px 20px; border-radius: 6px; }
.slip-head { text-align: center; border-bottom: 1.5px solid #222; padding-bottom: 8px; margin-bottom: 12px; }
.slip-row { display: flex; justify-content: space-between; padding: 5px 0; border-bottom: 1px dotted #ccc; font-size: 13px; }
.slip-amt { background: #ecfdf5; border: 1.5px solid #15803d; padding: 10px; text-align: center; margin: 12px 0; border-radius: 4px; }
.slip-sigs { display: flex; justify-content: space-between; margin-top: 36px; font-size: 12px; }
.slip-sig { width: 210px; text-align: center; border-top: 1px solid #222; padding-top: 4px; font-weight: 600; }
@media print { .no-print { display: none; } body { padding: 0; } }
</style>
</head>
<body>
<div class="slip-box">
    <div class="slip-head">
        <div style="font-size:18px;font-weight:800;"><?= e($titleCenter) ?></div>
        <div style="font-size:13px;font-weight:700;margin-top:2px;">CASH HANDOVER RECEIPT TO OWNER / DOCTOR SAHIB</div>
        <div style="font-size:12px;color:#444;">Slip #: <strong><?= e($slip['handover_code']) ?></strong></div>
    </div>
    <div class="slip-row"><span>Date &amp; Time:</span><strong><?= e(format_datetime($slip['handover_datetime'])) ?></strong></div>
    <div class="slip-row"><span>Handed Over By (Staff):</span><strong><?= e($slip['from_staff_name']) ?></strong></div>
    <div class="slip-row"><span>Received By (Owner):</span><strong><?= e($slip['to_recipient']) ?></strong></div>
    <div class="slip-row"><span>Payment Mode:</span><strong><?= e($slip['payment_mode']) ?></strong></div>
    <div class="slip-row"><span>Details / Notes:</span><strong><?= e($slip['notes'] ?: 'Shift / Day Cash Handover') ?></strong></div>
    <div class="slip-row"><span>Digital Verification:</span><strong><?= $isVer ? ('VERIFIED by ' . e($slip['verified_by_name']) . ' (' . e(format_datetime($slip['verified_at'])) . ')') : 'Pending Doctor Sahib Login Verification' ?></strong></div>
    <div class="slip-amt">
        <div style="font-size:12px;color:#166534;">TOTAL AMOUNT HANDED OVER (ڈاکٹر صاحب کو جمع شدہ رقم)</div>
        <div style="font-size:22px;font-weight:800;color:#14532d;"><?= e(format_money($slip['amount'])) ?></div>
    </div>
    <div class="slip-sigs">
        <div class="slip-sig">Handed Over By (<?= e($slip['from_staff_name']) ?>)</div>
        <div class="slip-sig">Received By (<?= e($slip['to_recipient']) ?>)</div>
    </div>
    <div class="no-print" style="text-align:center;margin-top:16px;">
        <button onclick="window.print()" style="padding:6px 18px;font-weight:700;cursor:pointer;">Print Slip</button>
    </div>
</div>
</body>
</html><?php
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $postAction = $_POST['action'] ?? '';

    if ($postAction === 'start_shift') {
        try {
            $shiftSlotKey = trim((string)($_POST['shift_slot_key'] ?? ''));
            $openingCash = max(0.0, (float)($_POST['opening_cash'] ?? 0));
            $notes = trim((string)($_POST['shift_notes'] ?? ''));

            $staffUser = db_fetch_one(
                "SELECT id, full_name, username, status FROM users WHERE id = ? AND is_deleted = 0 LIMIT 1",
                [$uid],
                'i'
            );
            if (!$staffUser || $staffUser['status'] !== 'active') {
                throw new RuntimeException('Your user account is not active.');
            }

            $shiftId = bbms_start_daily_shift((int)$staffUser['id'], (string)$staffUser['full_name'], $openingCash, $notes, $shiftSlotKey);
            $startedRow = db_fetch_one("SELECT shift_slot, attendance_status FROM daily_shift_handovers WHERE id = ?", [$shiftId], 'i');
            audit_log('SHIFT_ATTENDANCE_MARKED', 'reports', $shiftId, (string)$staffUser['username'], null, [
                'staff_name' => $staffUser['full_name'],
                'shift_slot' => $startedRow['shift_slot'] ?? '',
                'attendance' => $startedRow['attendance_status'] ?? 'Present',
                'opening_cash' => $openingCash,
            ]);
            set_flash(
                'success',
                "Attendance marked {$startedRow['attendance_status']} for {$staffUser['full_name']} (" . date('h:i A') . "). Shift started at Opening Cash " . format_money($openingCash) . " (In/Out/Separation reset to 0)."
            );
            redirect('pages/daily_report.php?scope=shift&shift_id=' . $shiftId);
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/daily_report.php');
        }
    } elseif ($postAction === 'close_shift') {
        try {
            $shiftId = (int)($_POST['shift_id'] ?? 0);
            $handoverTo = trim((string)($_POST['handover_to'] ?? ''));
            $notes = trim((string)($_POST['handover_notes'] ?? ''));
            if ($handoverTo === '') {
                throw new RuntimeException('Please select the next employee to hand over this shift to.');
            }
            $closed = bbms_close_daily_shift($shiftId, $uid, $handoverTo, $notes);
            logout_user();
            session_start();
            set_flash(
                'success',
                "Shift {$closed['shift_code']} closed & handed over to {$handoverTo} (Closing Cash: " . format_money($closed['closing_cash']) . "). You have been signed out — next operator please sign in to start the new shift."
            );
            redirect('login.php');
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/daily_report.php');
        }
    } elseif ($postAction === 'save_shift_timings') {
        require_any_perm(['settings.view', 'users.view']);
        $inputSchedules = $_POST['sched'] ?? [];
        bbms_save_shift_schedules(is_array($inputSchedules) ? $inputSchedules : []);
        audit_log('SHIFT_TIMINGS_UPDATED', 'settings', null, 'shift_schedules_json');
        set_flash('success', 'Shift timings updated successfully.');
        redirect('pages/daily_report.php');
    } elseif ($postAction === 'add_daily_expense') {
        try {
            $activeShift = bbms_get_open_shift();
            if (!$activeShift) {
                throw new RuntimeException('Please Start Shift above first so this Daily Expense deducts from your shift cash.');
            }
            $desc = trim((string)($_POST['expense_desc'] ?? ''));
            $amt = round((float)($_POST['expense_amount'] ?? 0), 2);
            if ($desc === '') {
                throw new RuntimeException('Please enter expense description (e.g. Ballpoints, Chair repair).');
            }
            if ($amt <= 0) {
                throw new RuntimeException('Please enter an expense amount greater than 0.');
            }
            $expCode = next_document_number('expense');
            $expId = db_insert(
                "INSERT INTO expenses (expense_code, expense_date, category, amount, payment_method, vendor_name, description, created_by, approved_by, approved_at, status)
                 VALUES (?, CURDATE(), 'Daily Expense', ?, 'Cash', 'Counter Daily Expense', ?, ?, ?, NOW(), 'Approved')",
                [$expCode, $amt, $desc, $uid, $uid]
            );
            audit_log('DAILY_SHIFT_EXPENSE_ADDED', 'reports', $expId, $expCode, null, ['amount' => $amt, 'desc' => $desc, 'shift_id' => (int)$activeShift['id']]);
            set_flash('success', "Daily Expense added ({$desc}: " . format_money($amt) . ") and deducted from Shift Cash.");
            redirect('pages/daily_report.php?scope=shift&shift_id=' . (int)$activeShift['id']);
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/daily_report.php');
        }
    } elseif ($postAction === 'void_daily_expense') {
        try {
            $expId = (int)($_POST['expense_id'] ?? 0);
            $activeShift = bbms_get_open_shift();
            if (!$activeShift) {
                throw new RuntimeException('Cannot remove Daily Expense when no duty shift is active.');
            }
            $expRow = db_fetch_one("SELECT * FROM expenses WHERE id = ? AND category = 'Daily Expense' AND is_deleted = 0", [$expId], 'i');
            if (!$expRow) {
                throw new RuntimeException('Daily expense entry not found.');
            }
            bbms_assert_shift_mutable((int)$activeShift['id'], (string)($expRow['created_at'] ?? ''));
            db_exec(
                "UPDATE expenses SET status = 'Voided', is_deleted = 1, deleted_at = NOW(), deleted_by = ? WHERE id = ?",
                [$uid, $expId],
                'ii'
            );
            audit_log('DAILY_SHIFT_EXPENSE_VOIDED', 'reports', $expId, (string)$expRow['expense_code']);
            set_flash('info', "Removed Daily Expense {$expRow['expense_code']} (" . format_money($expRow['amount']) . ").");
            if ($activeShift) {
                redirect('pages/daily_report.php?scope=shift&shift_id=' . (int)$activeShift['id']);
            }
            redirect('pages/daily_report.php');
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/daily_report.php');
        }
    } elseif ($postAction === 'mark_issue_share_paid') {
        try {
            $res = bbms_mark_issue_share_paid((int)($_POST['issue_id'] ?? 0), $uid);
            set_flash('success', "Share (" . format_money($res['share_amount']) . ") marked Paid in Cash for {$res['issue_code']}.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        $retShift = (int)($_POST['ret_shift_id'] ?? 0);
        redirect($retShift > 0 ? ('pages/daily_report.php?scope=shift&shift_id=' . $retShift) : 'pages/daily_report.php');
    } elseif ($postAction === 'record_owner_deposit') {
        try {
            $depAmt = (float)($_POST['deposit_amount'] ?? 0);
            $depTo = trim((string)($_POST['to_recipient'] ?? 'Doctor Sahib (Owner)'));
            $depFrom = trim((string)($_POST['from_staff_name'] ?? $currentUserName));
            $depMode = trim((string)($_POST['payment_mode'] ?? 'Cash'));
            $depNotes = trim((string)($_POST['deposit_notes'] ?? ''));
            $depShiftId = (int)($_POST['shift_id'] ?? 0);
            $rec = bbms_record_owner_cash_handover($depAmt, $depTo, $depMode, $depNotes, $uid, $depShiftId > 0 ? $depShiftId : null, $depFrom);
            set_flash('success', "Recorded Owner Cash Handover {$rec['handover_code']}: " . format_money($rec['amount']) . " ({$depMode}) handed over to {$rec['to_recipient']} by {$rec['from_staff_name']}.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        $retShift = (int)($_POST['ret_shift_id'] ?? 0);
        redirect($retShift > 0 ? ('pages/daily_report.php?scope=shift&shift_id=' . $retShift) : 'pages/daily_report.php');
    } elseif ($postAction === 'verify_owner_deposit') {
        try {
            $ver = bbms_verify_owner_cash_handover((int)($_POST['deposit_id'] ?? 0), $uid, $currentUserName);
            set_flash('success', "Verified receipt of {$ver['handover_code']} (" . format_money($ver['amount']) . " from {$ver['from_staff_name']}) by {$ver['verified_by_name']}. Permanently locked as proof.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/daily_report.php');
    } elseif ($postAction === 'void_owner_deposit') {
        try {
            bbms_void_owner_cash_handover((int)($_POST['deposit_id'] ?? 0), $uid);
            set_flash('info', 'Owner cash handover entry voided.');
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/daily_report.php');
    }
}

$todayStr = date('Y-m-d');
$hasExplicitDate = !empty($_GET['date']);
$reportDate = bbms_parse_date((string)($_GET['date'] ?? ''), $todayStr) ?: $todayStr;
$staffFilter = (int)($_GET['staff_id'] ?? 0);
$scopeParam = trim((string)($_GET['scope'] ?? ''));
$shiftFilterParam = in_array($_GET['shift_filter'] ?? '', ['full_day', 'morning', 'night'], true) ? $_GET['shift_filter'] : '';
$requestedShiftId = (int)($_GET['shift_id'] ?? 0);

$openShift = bbms_get_open_shift();
$selectedShift = null;
$awaitingShiftStart = false;
$resolvedScope = null;

if ($requestedShiftId > 0) {
    $selectedShift = db_fetch_one("SELECT * FROM daily_shift_handovers WHERE id = ?", [$requestedShiftId], 'i') ?: null;
    $scope = $selectedShift ? 'shift' : ($openShift ? 'shift' : 'idle');
} elseif ($shiftFilterParam !== '' || $scopeParam === 'day' || ($hasExplicitDate && $reportDate !== $todayStr)) {
    $scope = 'day';
    $effectiveFilter = $shiftFilterParam !== '' ? $shiftFilterParam : 'full_day';
    $resolvedScope = bbms_resolve_shift_report_scope($reportDate, $effectiveFilter, 0);
} elseif ($openShift !== null) {
    $scope = 'shift';
    $selectedShift = $openShift;
} else {
    $scope = 'idle';
    $awaitingShiftStart = true;
}

$useShiftMode = ($scope === 'shift' && $selectedShift !== null);
$isClosedShiftView = ($useShiftMode && ($selectedShift['status'] ?? '') === 'Closed');
$isReadOnlyReport = $isClosedShiftView || ($scope === 'day');
$sinceDt = $useShiftMode ? $selectedShift['started_at'] : ($resolvedScope ? $resolvedScope['since_dt'] : null);
$untilDt = $useShiftMode ? ($selectedShift['ended_at'] ?: null) : ($resolvedScope ? $resolvedScope['until_dt'] : null);
$openingCash = $useShiftMode ? (float)$selectedShift['opening_cash'] : ($resolvedScope ? (float)$resolvedScope['opening_cash'] : 0.0);

if ($awaitingShiftStart) {
    $zeroGroups = [];
    foreach (get_blood_groups() as $g) {
        $zeroGroups[$g] = ['in' => 0, 'out' => 0];
    }
    $zeroGroups['FFP'] = ['in' => 0, 'out' => 0];
    $zeroGroups['SEPARATION_ONLY'] = ['in' => 0, 'out' => 0];
    $summary = [
        'date' => $todayStr,
        'use_shift_window' => false,
        'since_dt' => null,
        'until_dt' => null,
        'totals' => [
            'opening_cash' => 0.0,
            'bags_in' => 0,
            'bags_in_purchased' => 0,
            'bags_in_donated' => 0,
            'bags_in_separation' => 0,
            'bags_in_pending' => 0,
            'bags_out' => 0,
            'out_tx_count' => 0,
            'sales_billed' => 0.0,
            'cash_in' => 0.0,
            'bank_in' => 0.0,
            'cash_refund' => 0.0,
            'bank_refund' => 0.0,
            'receivable_due' => 0.0,
            'cash_out' => 0.0,
            'bank_out' => 0.0,
            'payable_due' => 0.0,
            'issue_share_unpaid' => 0.0,
            'issue_share_paid' => 0.0,
            'separation_count' => 0,
            'separation_fees' => 0.0,
            'net_cash_hand' => 0.0,
        ],
        'group_movement' => $zeroGroups,
        'stock_out_rows' => [],
        'stock_in_rows' => [],
        'payment_rows' => [],
        'receivable_due_rows' => [],
        'expense_rows' => [],
        'separation_rows' => [],
        'consumable_movements' => [],
    ];
} else {
    $summary = bbms_get_daily_working_summary(
        $reportDate,
        $staffFilter > 0 ? $staffFilter : null,
        $sinceDt,
        $untilDt,
        $openingCash
    );
}

$totals = $summary['totals'];
$stockNow = bbms_get_current_stock_snapshot();
$openSnapJson = $useShiftMode ? ($selectedShift['opening_stock_json'] ?? '') : ($resolvedScope['opening_stock_json'] ?? '');
$closeSnapJson = $useShiftMode ? ($selectedShift['closing_stock_json'] ?? '') : ($resolvedScope['closing_stock_json'] ?? '');
$snaps = bbms_resolve_window_stock_snaps(
    $stockNow,
    $openSnapJson,
    $closeSnapJson,
    $summary['group_movement'] ?? [],
    $untilDt,
    $awaitingShiftStart
);
$displayOpeningSnap = $snaps['open'];
$effectiveEndStock = $snaps['close'];

$dailyExpenseRows = array_values(array_filter(
    $summary['expense_rows'] ?? [],
    fn($ex) => ($ex['category'] ?? '') === 'Daily Expense'
));
$dailyExpenseTotal = 0.0;
foreach ($dailyExpenseRows as $de) {
    $dailyExpenseTotal += (float)$de['amount'];
}

$consumableItems = $awaitingShiftStart ? [] : bbms_get_consumables();
$labSummary = $awaitingShiftStart
    ? null
    : bbms_lab_get_summary($reportDate, $sinceDt, $untilDt, $useShiftMode ? (int)$selectedShift['id'] : null);
$consShiftMov = $awaitingShiftStart
    ? []
    : bbms_get_consumables_window_summary($consumableItems, $summary['consumable_movements'] ?? [], $untilDt);

$shiftSchedules = bbms_get_shift_schedules();
$detectedSlotKey = bbms_detect_shift_slot();
$staffUsers = db_fetch_all("SELECT id, full_name, username FROM users WHERE is_deleted = 0 AND status = 'active' ORDER BY full_name ASC");
$shiftHistory = db_fetch_all("SELECT * FROM daily_shift_handovers ORDER BY id DESC LIMIT 20");

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $csvRows = [];
    foreach (get_blood_groups() as $bg) {
        $m = $summary['group_movement'][$bg] ?? ['in' => 0, 'out' => 0];
        $openVal = (int)($displayOpeningSnap['groups'][$bg] ?? 0);
        $nowVal = (int)($effectiveEndStock['groups'][$bg] ?? 0);
        $csvRows[] = [format_blood_group($bg), $openVal, (int)$m['in'], (int)$m['out'], $nowVal];
    }
    $ffpM = $summary['group_movement']['FFP'] ?? ['in' => 0, 'out' => 0];
    $csvRows[] = ['FFP (Fresh Frozen Plasma)', (int)($displayOpeningSnap['ffp'] ?? 0), (int)$ffpM['in'], (int)$ffpM['out'], (int)($effectiveEndStock['ffp'] ?? 0)];
    $csvRows[] = ['Pending Stock (Unapproved)', (int)($effectiveEndStock['pending'] ?? 0), 0, 0, (int)($effectiveEndStock['pending'] ?? 0)];
    foreach ($consumableItems as $ci) {
        $cid = (int)$ci['id'];
        $cm = $consShiftMov[$cid] ?? ['in' => 0, 'used' => 0];
        $csvRows[] = ['Consumable: ' . $ci['item_name'], '', $cm['in'], $cm['used'], (int)$ci['quantity'] . ' ' . $ci['unit_label']];
    }
    stream_csv(
        'shift_handover_stock_' . $reportDate . '.csv',
        ['Item / Blood Group', 'Opening Stock', 'Stock In (+)', 'Stock Out (-)', 'Ready Stock (Now)'],
        $csvRows
    );
}

$page_title = 'Daily Stock & Shift Handover Report';
$page_subtitle = 'اسٹاک ہینڈ اوور، حاضری اور روزمرہ خرچہ — Opening Stock -> In / Out -> Ready Stock, Consumables, Separation, Daily Expense, Cash & Due';
$breadcrumbs = [['label' => 'Daily Stock Report']];
$activeSheetUrl = $useShiftMode && $selectedShift
    ? url('pages/shift_sheet.php?shift_id=' . (int)$selectedShift['id'])
    : url('pages/shift_sheet.php?date=' . urlencode($reportDate) . '&shift_filter=' . urlencode($shiftFilterParam ?: 'full_day'));
$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<a href="' . e($activeSheetUrl) . '" class="btn btn-sm btn-primary fw-semibold" id="btnOpenShiftSheetTop"><i class="bi bi-file-earmark-text me-1"></i>Printable Register Sheet</a>'
    . '<button type="button" id="btnRefreshDailyReport" class="btn btn-sm btn-outline-success fw-semibold" onclick="window.location.reload()"><i class="bi bi-arrow-clockwise me-1"></i>Refresh Stock</button>'
    . '<a href="' . e(url('pages/simple_reports.php?tab=due')) . '" class="btn btn-sm btn-outline-primary"><i class="bi bi-exclamation-circle me-1"></i>Due &amp; Sales Reports</a>'
    . ($awaitingShiftStart ? '' : '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark"><i class="bi bi-printer me-1"></i>Print</button>')
    . '</div>';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
include __DIR__ . '/../includes/layout_start.php';
?>
<style>
@page { size: A4 portrait; margin: 7mm 9mm; }
@media print {
    html, body { font-size: 10.5px !important; background: #fff !important; height: auto !important; min-height: 0 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .bbms-shell, .bbms-main, .bbms-content { display: block !important; min-height: 0 !important; height: auto !important; margin: 0 !important; padding: 0 !important; animation: none !important; opacity: 1 !important; transform: none !important; }
    .bbms-card { margin-bottom: 5px !important; break-inside: avoid; page-break-inside: avoid; }
    .bbms-card-header { padding: 4px 8px !important; font-size: 10.5px !important; }
    #drPrintHeader h5 { font-size: 13px !important; }
    #drPrintHeader .small { font-size: 9.5px !important; }
    #drStockMatrixGrid .bbms-blood-tile { padding: 5px 6px !important; }
    #drStockMatrixGrid .dr-bg-row { display: grid !important; grid-template-columns: repeat(4, 1fr) !important; gap: 4px !important; }
    #drStockMatrixGrid .dr-bg-col { width: 100% !important; max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
    #drStockMatrix .badge { font-size: 8.5px !important; padding: 1px 4px !important; }
    #drConsumablesHandover .p-2 { padding: 5px 7px !important; }
    #drConsumablesHandover .row { display: grid !important; grid-template-columns: repeat(auto-fit, minmax(72px, 1fr)) !important; gap: 4px !important; margin: 0 !important; }
    #drConsumablesHandover .row > [class*="col-"] { width: 100% !important; max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
    #drConsumablesHandover .border.rounded { padding: 3px 4px !important; }
    #drConsumablesHandover .fs-4 { font-size: 13px !important; margin: 1px 0 !important; }
    #drConsumablesHandover .small, #drConsumablesHandover .text-muted { font-size: 8.5px !important; line-height: 1.15 !important; }
    #drSeparationShift table th, #drSeparationShift table td,
    #drDailyExpense table th, #drDailyExpense table td { padding: 2px 6px !important; font-size: 9.5px !important; }
    #drDailyExpense .dr-exp-body { padding: 4px 8px !important; }
    #drDailyExpense .dr-exp-body.dr-exp-empty { display: none !important; }
    #drDailyExpense .mt-3.border-top.pt-2 { margin-top: 0 !important; border-top: 0 !important; padding-top: 0 !important; }
    #drBottomCashDue .bbms-stat-card { padding: 6px 10px !important; }
    #drBottomCashDue .fs-3 { font-size: 15px !important; }
    #drBottomCashDue .text-muted { display: none !important; }
    .dr-print-sigs { margin-top: 14px !important; padding-top: 8px !important; font-size: 10px !important; break-inside: avoid; page-break-inside: avoid; }
}
</style>

<!-- Duty Shift / Password Attendance & Handover Card (Top Priority) -->
<div class="bbms-card p-3 mb-3 border bbms-no-print <?= $openShift ? 'border-primary' : 'border-secondary-subtle' ?>">
    <?php if ($isClosedShiftView): ?>
    <div class="alert alert-info py-2 px-3 mb-0 small d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <span class="badge bg-dark me-1">READ-ONLY ARCHIVE</span>
            <strong>Closed Shift:</strong> <?= e($selectedShift['shift_code']) ?> — <?= e($selectedShift['staff_name']) ?>
            <?php if (!empty($selectedShift['shift_slot'])): ?> &bull; <?= e($selectedShift['shift_slot']) ?><?php endif; ?>
            (<?= e(format_datetime($selectedShift['started_at'])) ?> &rarr; <?= e(format_datetime($selectedShift['ended_at'])) ?>)
            <?php if ($selectedShift['handover_to']): ?> &bull; Handed over to: <strong><?= e($selectedShift['handover_to']) ?></strong><?php endif; ?>
        </div>
        <div class="d-flex gap-2">
            <button type="button" onclick="window.print()" class="btn btn-sm btn-dark py-0 px-2"><i class="bi bi-printer me-1"></i>Print</button>
            <a href="<?= e(url('pages/daily_report.php')) ?>" class="btn btn-sm btn-outline-dark py-0 px-2">Back to Current Shift</a>
        </div>
    </div>
    <?php elseif ($openShift): ?>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <div class="d-flex align-items-center flex-wrap gap-2">
                <span class="badge bg-primary">ACTIVE SHIFT</span>
                <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-person-check me-1"></i><?= e($openShift['attendance_status'] ?: 'Present') ?></span>
                <?php if (!empty($openShift['shift_slot'])): ?>
                <span class="badge bg-light text-dark border"><?= e($openShift['shift_slot']) ?></span>
                <?php endif; ?>
                <strong><?= e($openShift['shift_code']) ?></strong>
            </div>
            <div class="mt-1 small">
                On Duty: <strong class="text-dark"><?= e($openShift['staff_name']) ?></strong> &bull;
                Checked In: <strong><?= e(format_datetime($openShift['started_at'])) ?></strong> &bull;
                Opening Cash: <strong><?= format_money($totals['opening_cash']) ?></strong>
            </div>
        </div>
        <div class="small text-muted">
            <a href="#drCloseShiftBox" class="btn btn-sm btn-outline-dark py-0 px-2"><i class="bi bi-arrow-down-circle me-1"></i>Close &amp; Handover at Bottom</a>
        </div>
    </div>
    <?php else: ?>
    <div class="mb-2">
        <div class="fw-bold text-dark"><i class="bi bi-person-check text-primary me-2"></i>Start Duty Shift &amp; Mark Attendance (اپنی شفٹ شروع کریں)</div>
        <div class="small text-muted">Logged-in operator is assigned automatically. Select your Shift Schedule &amp; Opening Cash (Blood In/Out &amp; Separation start at <strong>0</strong>).</div>
    </div>
    <form method="post" class="row g-2 align-items-end bbms-no-print" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="start_shift">
        <div class="col-12 col-md-4">
            <label class="form-label small fw-semibold mb-1">On-Duty Operator (Auto from Login)</label>
            <input type="text" class="form-control form-control-sm bg-light fw-bold" value="<?= e($currentUserName) ?>" readonly>
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small fw-semibold mb-1">Shift Schedule</label>
            <select name="shift_slot_key" class="form-select form-select-sm" data-no-search="1">
                <?php foreach ($shiftSchedules as $sk => $sv): ?>
                <option value="<?= e($sk) ?>" <?= $detectedSlotKey === $sk ? 'selected' : '' ?>><?= e($sv['label']) ?> (<?= e($sv['start']) ?>-<?= e($sv['end']) ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Opening Cash</label>
            <input type="number" step="0.01" min="0" name="opening_cash" class="form-control form-control-sm" value="0">
        </div>
        <div class="col-12 col-md-3">
            <button type="submit" class="btn btn-sm btn-primary w-100 fw-semibold"><i class="bi bi-play-circle me-1"></i>Start Shift</button>
        </div>
    </form>
    <?php endif; ?>

    <!-- Search By Date & Shift (Morning 8AM-8PM / Night 8PM-8AM / Full Day) -->
    <div class="mt-2 pt-2 border-top bbms-no-print">
        <form method="get" class="row g-2 align-items-end">
            <input type="hidden" name="scope" value="day">
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">Search Date (DD/MM/YYYY)</label>
                <input type="text" name="date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y', strtotime($reportDate))) ?>" placeholder="DD/MM/YYYY">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold mb-1">Search By Shift (شفٹ منتخب کریں)</label>
                <select name="shift_filter" class="form-select form-select-sm" data-no-search="1">
                    <option value="full_day" <?= ($shiftFilterParam === 'full_day' || $shiftFilterParam === '') ? 'selected' : '' ?>>Full Day (Morning + Night Combined)</option>
                    <option value="morning" <?= $shiftFilterParam === 'morning' ? 'selected' : '' ?>>Morning Shift (08:00 AM - 08:00 PM)</option>
                    <option value="night" <?= $shiftFilterParam === 'night' ? 'selected' : '' ?>>Night Shift (08:00 PM - 08:00 AM)</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <button type="submit" class="btn btn-sm btn-blood w-100 fw-semibold"><i class="bi bi-search me-1"></i>View Shift</button>
            </div>
            <div class="col-6 col-md-3">
                <a href="<?= e($activeSheetUrl) ?>" class="btn btn-sm btn-dark w-100 fw-semibold"><i class="bi bi-file-earmark-richtext me-1"></i>Printable Sheet (پرنٹ شیٹ)</a>
            </div>
            <div class="col-12 col-md-2 text-md-end">
                <?php if ($openShift && $scope !== 'shift'): ?>
                <a href="<?= e(url('pages/daily_report.php')) ?>" class="btn btn-sm btn-outline-primary w-100">Active Shift</a>
                <?php endif; ?>
            </div>
        </form>
        <?php if ($resolvedScope !== null): ?>
        <div class="alert alert-info py-1 px-2 small mt-2 mb-0 d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <strong><?= e($resolvedScope['label']) ?></strong> (<?= e(format_date($reportDate)) ?>) &bull;
                <strong>Staff On Duty:</strong> <?= e($resolvedScope['staff_summary']) ?>
            </div>
            <a href="<?= e(url('pages/shift_sheet.php?date=' . urlencode($reportDate) . '&shift_filter=' . urlencode($resolvedScope['filter']))) ?>" class="btn btn-sm btn-primary py-0 px-2">Open Register Sheet &rarr;</a>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($canManageShifts && !$isClosedShiftView): ?>
    <details class="mt-2 pt-2 border-top bbms-no-print">
        <summary class="small fw-semibold text-primary" style="cursor:pointer;">
            <i class="bi bi-clock-history me-1"></i>Admin: Configure Shift Timings (شفٹ ٹائمنگ ایڈجسٹ کریں)
        </summary>
        <form method="post" class="row g-2 align-items-end mt-2">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_shift_timings">
            <?php foreach ($shiftSchedules as $sk => $sv): ?>
            <div class="col-12 col-md-6">
                <div class="border rounded p-2 bg-light-subtle">
                    <label class="form-label small fw-bold mb-1"><?= e($sv['label']) ?></label>
                    <input type="hidden" name="sched[<?= e($sk) ?>][label]" value="<?= e($sv['label']) ?>">
                    <div class="d-flex gap-1 align-items-center">
                        <input type="time" name="sched[<?= e($sk) ?>][start]" class="form-control form-control-sm" value="<?= e($sv['start']) ?>" required>
                        <span class="small text-muted">to</span>
                        <input type="time" name="sched[<?= e($sk) ?>][end]" class="form-control form-control-sm" value="<?= e($sv['end']) ?>" required>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
            <div class="col-12 text-end">
                <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-save me-1"></i>Save Shift Timings</button>
            </div>
        </form>
    </details>
    <?php endif; ?>
</div>

<?php if (!$awaitingShiftStart): ?>
<!-- Print Header Summary -->
<div class="d-none d-print-block mb-2 border-bottom pb-1" id="drPrintHeader">
    <h5 class="mb-0 fw-bold"><?= e(bbms_center_title()) ?> — Daily Stock &amp; Shift Handover Sheet</h5>
    <div class="small text-muted">
        Report Date: <strong><?= e(format_date($reportDate)) ?></strong> &bull;
        Scope: <strong><?= $useShiftMode ? ('Shift ' . e($selectedShift['shift_code']) . ' — ' . e($selectedShift['staff_name']) . ' (' . e($selectedShift['attendance_status'] ?: 'Present') . ')') : ($resolvedScope ? (e($resolvedScope['label']) . ' — ' . e($resolvedScope['staff_summary'])) : 'Full Date Summary') ?></strong> &bull;
        Opening Cash: <strong><?= format_money($totals['opening_cash']) ?></strong> &bull;
        Printed: <?= e(date('d/m/Y h:i A')) ?>
    </div>
</div>

<!-- 1. Stock Movement & Current Handover Balance (Dashboard-Style +ve / -ve Tiles with Quick Actions) -->
<?php
$bgMetaMap = [];
foreach (get_lookups('blood_group') as $bl) {
    $bgMetaMap[$bl['item_code']] = $bl['meta'] ?? [];
}
$posGroups = array_values(array_filter(get_blood_groups(), fn($g) => str_ends_with($g, '+')));
$negGroups = array_values(array_filter(get_blood_groups(), fn($g) => str_ends_with($g, '-')));
$renderShiftBgTile = function (string $bg) use ($summary, $displayOpeningSnap, $effectiveEndStock, $bgMetaMap, $isReadOnlyReport): string {
    $m = $summary['group_movement'][$bg] ?? ['in' => 0, 'out' => 0, 'discard' => 0];
    $openVal = (int)($displayOpeningSnap['groups'][$bg] ?? 0);
    $nowVal = (int)($effectiveEndStock['groups'][$bg] ?? 0);
    $inVal = (int)$m['in'];
    $outVal = (int)$m['out'];
    $discVal = (int)($m['discard'] ?? 0);
    $critThresh = (int)($bgMetaMap[$bg]['critical_threshold'] ?? 2);
    $lowThresh = (int)($bgMetaMap[$bg]['low_threshold'] ?? 5);
    $badge = $nowVal === 0
        ? '<span class="badge bg-danger">Out of Stock</span>'
        : ($nowVal <= $critThresh ? '<span class="badge bg-danger">Very Low</span>' : ($nowVal <= $lowThresh ? '<span class="badge bg-warning text-dark">Low</span>' : '<span class="badge bg-success-subtle text-success">Available</span>'));
    $levelCls = $nowVal <= $critThresh ? 'level-critical' : ($nowVal <= $lowThresh ? 'level-low' : '');

    $html = '<div class="col-12 col-md-3 dr-bg-col"><div class="bbms-blood-tile text-center ' . $levelCls . '">';
    $html .= '<div class="d-flex justify-content-between align-items-center gap-1 mb-1">';
    $html .= '<span class="fw-bold text-danger text-nowrap" style="font-size:clamp(1.02rem,3.6vw,1.3rem);">' . e(format_blood_group($bg)) . '</span>';
    $html .= $badge . '</div>';
    $html .= '<div class="fs-5 fw-bold my-1">' . $nowVal . ' <span class="small fw-normal text-muted">Bag' . ($nowVal === 1 ? '' : 's') . ' Ready</span></div>';
    $html .= '<div class="d-flex justify-content-between border-top pt-1 mt-1" style="font-size:0.72rem;">';
    $html .= '<span class="text-muted">Open: <strong class="text-dark">' . $openVal . '</strong></span>';
    $html .= '<span class="' . ($inVal > 0 ? 'text-primary fw-bold' : 'text-muted') . '">In: ' . ($inVal > 0 ? '+' . $inVal : '0') . '</span>';
    $html .= '<span class="' . ($outVal > 0 ? 'text-danger fw-bold' : 'text-muted') . '">Out: ' . ($outVal > 0 ? '-' . $outVal : '0') . '</span>';
    if ($discVal > 0) {
        $html .= '<span class="text-secondary fw-bold">Disc: -' . $discVal . '</span>';
    }
    $html .= '</div>';

    if (!$isReadOnlyReport) {
        $html .= '<div class="d-flex gap-1 mt-2 bbms-no-print">';
        $html .= '<a href="' . e(url('pages/inventory.php?blood_group=' . urlencode($bg) . '&status=Available')) . '" class="btn btn-sm btn-outline-dark flex-fill py-0 px-1" style="font-size:0.74rem;">Issue</a>';
        if (has_perm('emergency_finder.view') || has_perm('donations.create')) {
            $findHref = has_perm('emergency_finder.view')
                ? url('pages/emergency_finder.php?blood_group=' . urlencode($bg))
                : url('pages/quick_donate.php?blood_group=' . urlencode($bg));
            $addHref = url('pages/quick_donate.php?blood_group=' . urlencode($bg));
            $html .= '<button type="button" class="btn btn-sm btn-outline-danger flex-fill py-0 px-1 dr-donor-choice-btn" style="font-size:0.74rem;"'
                . ' data-bg-label="' . e(format_blood_group($bg)) . '"'
                . ' data-find-url="' . e($findHref) . '"'
                . ' data-add-url="' . e($addHref) . '"'
                . ' data-bs-toggle="modal" data-bs-target="#drDonorChoiceModal">Donors</button>';
        }
        $html .= '</div>';
        if (has_perm('inventory.create') || has_perm('issues.view')) {
            $html .= '<div class="d-flex gap-1 mt-1 bbms-no-print">';
            if (has_perm('inventory.create')) {
                $html .= '<a href="' . e(url('pages/stock_purchase.php?blood_group=' . urlencode($bg))) . '" class="btn btn-sm btn-outline-primary flex-fill fw-semibold py-0 px-1" style="font-size:0.74rem;"><i class="bi bi-arrow-down-circle me-1"></i>In</a>';
            }
            if (has_perm('issues.view')) {
                $html .= '<a href="' . e(url('pages/bulk_sale.php?blood_group=' . urlencode($bg))) . '" class="btn btn-sm btn-outline-danger flex-fill fw-semibold py-0 px-1" style="font-size:0.74rem;"><i class="bi bi-arrow-up-circle me-1"></i>Out</a>';
            }
            $html .= '</div>';
        }
    }
    $html .= '</div></div>';
    return $html;
};
$ffpM = $summary['group_movement']['FFP'] ?? ['in' => 0, 'out' => 0];
$ffpOpen = (int)($displayOpeningSnap['ffp'] ?? 0);
$ffpNow = (int)($effectiveEndStock['ffp'] ?? 0);
$pendingNow = (int)($effectiveEndStock['pending'] ?? 0);
?>
<div class="bbms-card mb-3" id="drStockMatrix">
    <div class="bbms-card-header flex-wrap gap-2">
        <span><i class="bi bi-droplet-half text-danger me-2"></i>Stock Movement &amp; Current Handover Balance (اسٹاک کی مکمل تفصیل)</span>
        <div class="small text-muted fw-normal">
            <?php if ($useShiftMode): ?>
            <span class="badge bg-primary-subtle text-primary border border-primary-subtle me-1">Active Shift Only</span>
            <?php else: ?>
            <span class="badge bg-info-subtle text-dark border me-1"><?= $resolvedScope ? e($resolvedScope['label']) : 'Full Date' ?>: <?= e(format_date($reportDate)) ?></span>
            <?php endif; ?>
            Opening: <strong><?= (int)($displayOpeningSnap['total_ready'] ?? 0) ?></strong> &bull;
            In: <strong class="text-primary"><?= (int)$totals['bags_in'] ?></strong> &bull;
            Out: <strong class="text-danger"><?= (int)$totals['bags_out'] ?></strong> &bull;
            <?php if ((int)($totals['bags_discarded'] ?? 0) > 0): ?>Discard: <strong class="text-secondary">-<?= (int)$totals['bags_discarded'] ?></strong> &bull; <?php endif; ?>
            Ready Now: <strong class="text-success"><?= (int)$effectiveEndStock['total_ready'] ?></strong> &bull;
            <a href="<?= e(url('pages/pending_stock.php')) ?>" class="text-decoration-none text-warning fw-semibold">Pending: <?= $pendingNow ?></a>
        </div>
    </div>
    <div class="p-3" id="drStockMatrixGrid">
        <div class="row g-2">
            <div class="col-6 col-md-12">
                <div class="row g-2 dr-bg-row">
                    <?php foreach ($posGroups as $bg): echo $renderShiftBgTile($bg); endforeach; ?>
                </div>
            </div>
            <div class="col-6 col-md-12">
                <div class="row g-2 dr-bg-row">
                    <?php foreach ($negGroups as $bg): echo $renderShiftBgTile($bg); endforeach; ?>
                </div>
            </div>
        </div>
        <div class="row g-2 mt-2">
            <div class="col-12 col-md-4">
                <div class="border rounded p-2 bg-info-subtle h-100 d-flex flex-column justify-content-between">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="fs-6 fw-bold text-dark lh-sm">FFP Stock <span class="badge bg-info text-dark align-middle ms-1" style="font-size:0.72rem;">Plasma</span></div>
                            <div class="fw-bold <?= $ffpNow === 0 ? 'text-danger' : 'text-dark' ?> mt-1" style="font-size:1.05rem;"><?= $ffpNow ?> <span class="small fw-normal text-muted">Bags</span></div>
                        </div>
                        <div class="text-end small text-muted" style="font-size:0.72rem;">
                            <div>Open: <strong><?= $ffpOpen ?></strong></div>
                            <div>In: <strong class="<?= $ffpM['in'] > 0 ? 'text-primary' : '' ?>"><?= $ffpM['in'] > 0 ? '+' . $ffpM['in'] : '0' ?></strong> &bull; Out: <strong class="<?= $ffpM['out'] > 0 ? 'text-danger' : '' ?>"><?= $ffpM['out'] > 0 ? '-' . $ffpM['out'] : '0' ?></strong><?= (int)($ffpM['discard'] ?? 0) > 0 ? (' &bull; Disc: <strong class="text-secondary">-' . (int)$ffpM['discard'] . '</strong>') : '' ?></div>
                        </div>
                    </div>
                    <?php if (!$isReadOnlyReport && has_perm('inventory.create')): ?>
                    <a href="<?= e(url('pages/stock_purchase.php?preset=ffp')) ?>" class="btn btn-sm btn-primary py-0 px-2 w-100 mt-2 bbms-no-print" style="font-size:0.78rem;"><i class="bi bi-plus-circle me-1"></i>Add FFP</a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-6 col-md-4">
                <a href="<?= e(url('pages/pending_stock.php')) ?>" class="text-decoration-none d-block h-100">
                    <div class="border rounded p-2 bg-warning-subtle h-100 d-flex flex-column justify-content-between">
                        <div>
                            <div class="fs-6 fw-bold text-dark lh-sm"><i class="bi bi-hourglass-split text-warning me-1"></i>Pending Stock</div>
                            <div class="fs-5 fw-bold <?= $pendingNow > 0 ? 'text-danger' : 'text-muted' ?> lh-sm mt-1"><?= $pendingNow ?> <span class="small fw-normal">Bags</span></div>
                        </div>
                        <div class="small fw-semibold text-dark mt-2 bbms-no-print">Check &amp; Approve &rarr;</div>
                    </div>
                </a>
            </div>
            <div class="col-6 col-md-4">
                <div class="border rounded p-2 bg-light h-100 d-flex flex-column justify-content-between">
                    <div>
                        <div class="fs-6 fw-bold text-dark lh-sm">Total Active Stock</div>
                        <div class="d-flex align-items-center flex-wrap gap-2 mt-2">
                            <span class="fs-4 fw-bold text-primary lh-1"><?= (int)$effectiveEndStock['total_ready'] ?> <span class="fs-6 fw-semibold text-secondary">Bags</span></span>
                            <a href="<?= e(url('pages/ready_stock_chart.php')) ?>" class="btn btn-sm btn-success fw-bold px-3 py-1 bbms-no-print" id="btnReadyStockChart" title="Open Printable Chart of All Ready Bags">
                                <i class="bi bi-table me-1"></i>Ready
                            </a>
                            <span class="badge bg-success d-none d-print-inline-block">Ready</span>
                        </div>
                    </div>
                    <div class="text-muted mt-2" style="font-size:0.75rem;">
                        Open: <?= (int)($displayOpeningSnap['total_ready'] ?? 0) ?> &bull;
                        In: <?= $totals['bags_in'] > 0 ? '+' . (int)$totals['bags_in'] : '0' ?> &bull;
                        Out: <?= $totals['bags_out'] > 0 ? '-' . (int)$totals['bags_out'] : '0' ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- 2. Separation Only (This Shift Service — Starts at 0 each shift) -->
<?php $sepShiftOrders = $awaitingShiftStart ? 0 : (int)$totals['separation_count']; ?>
<div class="bbms-card mb-3" id="drSeparationShift">
    <div class="bbms-card-header py-2 px-3">
        <span class="fs-6 fw-bold">
            <i class="bi bi-layers-half text-danger me-2"></i>Separation Only (This Shift):
            <strong class="<?= $sepShiftOrders > 0 ? 'text-success' : 'text-dark' ?>"><?= $sepShiftOrders ?> Order<?= $sepShiftOrders === 1 ? '' : 's' ?></strong>
            <?php if (!$awaitingShiftStart && (float)$totals['separation_fees'] > 0): ?>
            <span class="badge bg-success-subtle text-success ms-1"><?= format_money($totals['separation_fees']) ?></span>
            <?php endif; ?>
        </span>
        <?php if (!$isReadOnlyReport): ?>
        <a href="<?= e(url('pages/separation_only.php')) ?>" class="btn btn-sm btn-outline-danger py-1 px-2 fw-semibold bbms-no-print">
            <i class="bi bi-plus-circle me-1"></i>Add Separation
        </a>
        <?php endif; ?>
    </div>
    <?php if (!empty($summary['separation_rows'])): ?>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light"><tr><th>Code</th><th>Hospital</th><th>Group / Qty</th><th>Issued / Reserved</th><th class="text-end">Charges</th></tr></thead>
            <tbody>
                <?php foreach ($summary['separation_rows'] as $sp): ?>
                <tr>
                    <td><code><?= e($sp['sep_code']) ?></code></td>
                    <td class="fw-semibold"><?= e($sp['hospital_name']) ?></td>
                    <td><?= $sp['blood_group'] ? e(format_blood_group($sp['blood_group'])) : 'General' ?> &times; <?= (int)$sp['quantity'] ?></td>
                    <td><small>Iss: <?= e($sp['issued_components'] ?: '—') ?> | Res: <?= e($sp['reserved_components'] ?: '—') ?></small></td>
                    <td class="text-end fw-semibold"><?= format_money($sp['fee_amount']) ?> <small class="text-muted">(<?= e($sp['payment_method']) ?>)</small></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<!-- 3. Consumable Items Handover Balance -->
<div class="bbms-card mb-3" id="drConsumablesHandover">
    <div class="bbms-card-header py-2">
        <span><i class="bi bi-box2-heart text-primary me-2"></i>Consumable Items Handover Stock (سی پی ڈی بیگ اور کٹس اسٹاک)</span>
        <?php if (!$isReadOnlyReport): ?>
        <a href="<?= e(url('pages/consumables.php')) ?>" class="btn btn-sm btn-outline-primary py-0 px-2 bbms-no-print">Manage / Adjust</a>
        <?php endif; ?>
    </div>
    <div class="p-2 px-3">
        <div class="row g-2">
            <?php foreach ($consumableItems as $ci):
                $cid = (int)$ci['id'];
                $cm = $consShiftMov[$cid] ?? ['open' => (int)$ci['quantity'], 'in' => 0, 'used' => 0, 'close' => (int)$ci['quantity']];
                $cQty = (int)$cm['close'];
                $cLow = (int)$ci['low_threshold'];
                $cColor = $cQty === 0 ? 'text-danger' : ($cQty <= $cLow ? 'text-warning' : 'text-success');
            ?>
            <div class="col-6 col-sm-4 col-md-2">
                <div class="border rounded p-2 text-center bg-light-subtle h-100">
                    <div class="small fw-semibold text-dark text-truncate" title="<?= e($ci['item_name']) ?>"><?= e($ci['item_name']) ?></div>
                    <div class="fs-4 fw-bold <?= $cColor ?> lh-sm my-1"><?= $cQty ?></div>
                    <div class="text-muted" style="font-size:0.7rem;">
                        <?= e($ci['unit_label']) ?>
                        <span class="d-block">
                            Open: <strong><?= (int)$cm['open'] ?></strong>
                            <?= $cm['in'] > 0 ? ' &bull; <span class="text-primary">+' . $cm['in'] . '</span>' : '' ?>
                            <?= $cm['used'] > 0 ? ' &bull; <span class="text-danger">-' . $cm['used'] . '</span>' : '' ?>
                        </span>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- 4. Editable Daily Expense Slot (Deducts from Shift Total Cash) -->
<div class="bbms-card mb-3" id="drDailyExpense">
    <div class="bbms-card-header py-2">
        <span><i class="bi bi-cash-coin text-warning me-2"></i>Daily Expense (روزمرہ خرچہ — Deducted from Cash)</span>
        <span class="badge bg-danger-subtle text-danger"><?= format_money($dailyExpenseTotal) ?></span>
    </div>
    <div class="p-3 dr-exp-body<?= empty($dailyExpenseRows) ? ' dr-exp-empty' : '' ?>">
        <?php if (!$isReadOnlyReport): ?>
        <form method="post" class="row g-2 align-items-end bbms-no-print">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_daily_expense">
            <div class="col-12 col-md-6">
                <label class="form-label small fw-semibold mb-1">Expense Item / Description *</label>
                <input type="text" name="expense_desc" class="form-control form-control-sm" placeholder="e.g. Ballpoints, Chair repair, Tea..." required>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold mb-1">Amount (PKR) *</label>
                <input type="number" step="0.01" min="1" name="expense_amount" class="form-control form-control-sm" placeholder="0.00" required>
            </div>
            <div class="col-6 col-md-3">
                <button type="submit" class="btn btn-sm btn-warning text-dark fw-semibold w-100">
                    <i class="bi bi-dash-circle me-1"></i>Deduct Expense
                </button>
            </div>
        </form>
        <?php elseif (empty($dailyExpenseRows)): ?>
        <div class="small text-muted">No daily expenses recorded in this shift.</div>
        <?php endif; ?>

        <?php if (!empty($dailyExpenseRows)): ?>
        <div class="table-responsive <?= !$isReadOnlyReport ? 'mt-3 border-top pt-2' : '' ?>">
            <table class="table table-sm align-middle mb-0 small">
                <thead class="table-light"><tr><th>Time</th><th>Description</th><th>By</th><th class="text-end">Amount</th><?php if (!$isReadOnlyReport): ?><th class="bbms-no-print text-end">Remove</th><?php endif; ?></tr></thead>
                <tbody>
                    <?php foreach ($dailyExpenseRows as $de): ?>
                    <tr>
                        <td><?= e(date('h:i A', strtotime($de['created_at']))) ?></td>
                        <td class="fw-semibold"><?= e($de['description']) ?></td>
                        <td><?= e($de['staff_name']) ?></td>
                        <td class="text-end fw-bold text-danger">-<?= format_money($de['amount']) ?></td>
                        <?php if (!$isReadOnlyReport): ?>
                        <td class="text-end bbms-no-print">
                            <form method="post" class="d-inline" onsubmit="return confirm('Remove this daily expense?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="void_daily_expense">
                                <input type="hidden" name="expense_id" value="<?= (int)$de['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" title="Remove"><i class="bi bi-x"></i></button>
                            </form>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- 4B. Lab Register & Lab Expense Summary (Linked to Full Lab Sheet) -->
<?php if (has_perm('laboratory.view')):
$lt = $labSummary['totals'] ?? [];
$labSheetUrl = 'pages/lab_register.php?date=' . urlencode($reportDate) . '&scope=' . ($useShiftMode ? 'shift' : 'day') . ($useShiftMode && $selectedShift ? '&shift_id=' . (int)$selectedShift['id'] : '');
?>
<div class="bbms-card mb-3" id="drLabRegisterSummary">
    <div class="bbms-card-header py-2">
        <span><i class="bi bi-clipboard2-pulse text-primary me-2"></i>Lab Sheet &amp; Expense Summary (لیب رجسٹر اور لیب خرچہ)</span>
        <a href="<?= e(url($labSheetUrl)) ?>" class="btn btn-sm btn-outline-primary py-0 px-2 bbms-no-print">
            <?= $isReadOnlyReport ? 'View Lab Sheet' : 'Open / Add Lab Entry' ?>
        </a>
    </div>
    <div class="p-2 px-3">
        <div class="row g-2 text-center small">
            <div class="col-4 col-md-2">
                <div class="border rounded p-2 bg-light-subtle">
                    <div class="text-muted" style="font-size:0.7rem;">Tests</div>
                    <div class="fw-bold"><?= (int)($lt['entry_count'] ?? 0) ?></div>
                </div>
            </div>
            <div class="col-4 col-md-2">
                <div class="border rounded p-2 bg-success-subtle bg-opacity-25">
                    <div class="text-success" style="font-size:0.7rem;">Received</div>
                    <div class="fw-bold text-success"><?= format_money($lt['received_amount'] ?? 0) ?></div>
                </div>
            </div>
            <div class="col-4 col-md-2">
                <div class="border rounded p-2 bg-primary-subtle bg-opacity-25">
                    <div class="text-primary" style="font-size:0.7rem;">لینے ہیں (Due)</div>
                    <div class="fw-bold text-primary"><?= format_money($lt['total_lenay_hain'] ?? 0) ?></div>
                </div>
            </div>
            <div class="col-4 col-md-2">
                <div class="border rounded p-2 bg-danger-subtle bg-opacity-25">
                    <div class="text-danger" style="font-size:0.7rem;">دینے ہیں (Share/Due)</div>
                    <div class="fw-bold text-danger"><?= format_money($lt['total_denay_hain'] ?? 0) ?></div>
                </div>
            </div>
            <div class="col-4 col-md-2">
                <div class="border rounded p-2 bg-warning-subtle bg-opacity-25">
                    <div class="text-dark" style="font-size:0.7rem;">Lab Expense</div>
                    <div class="fw-bold text-danger"><?= format_money($lt['expense_paid'] ?? 0) ?></div>
                </div>
            </div>
            <div class="col-4 col-md-2">
                <div class="border rounded p-2 bg-light border-success">
                    <div class="text-success fw-semibold" style="font-size:0.7rem;">Final Lab Cash</div>
                    <div class="fw-bold text-dark"><?= format_money($lt['final_amount'] ?? 0) ?></div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- 4C. Issue Referral / Dr Shares (Only shown if any issue in this shift/date has Share > 0) -->
<?php
$drShareRows = array_values(array_filter(
    array_merge($summary['stock_out_rows'] ?? [], $summary['direct_bleed_rows'] ?? []),
    fn($r) => (float)($r['share_amount'] ?? 0) > 0.009
));
?>
<?php if (!empty($drShareRows)): ?>
<div class="bbms-card mb-3" id="drIssueShareBox">
    <div class="bbms-card-header py-2">
        <span><i class="bi bi-person-badge text-danger me-2"></i>Issue Referral / Doctor Shares (دینے ہیں)</span>
        <span class="small">
            Unpaid: <strong class="text-danger"><?= format_money($totals['issue_share_unpaid'] ?? 0) ?></strong>
            &bull; Paid: <strong class="text-success"><?= format_money($totals['issue_share_paid'] ?? 0) ?></strong>
        </span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light"><tr><th>Issue #</th><th>Patient</th><th>Ref By</th><th class="text-end">Share</th><th>Status / Action</th></tr></thead>
            <tbody>
                <?php foreach ($drShareRows as $srRow):
                    $isPaidSh = !empty($srRow['share_paid']);
                ?>
                <tr>
                    <td><code><?= e($srRow['issue_code']) ?></code></td>
                    <td><?= e($srRow['patient_name']) ?></td>
                    <td><?= e($srRow['ref_by'] ?: '—') ?></td>
                    <td class="text-end fw-bold <?= $isPaidSh ? 'text-success' : 'text-danger' ?>"><?= format_money($srRow['share_amount']) ?></td>
                    <td>
                        <?php if ($isPaidSh): ?>
                            <span class="badge bg-success-subtle text-success">Paid ✓</span>
                        <?php elseif (!$isReadOnlyReport): ?>
                            <form method="post" class="d-inline bbms-no-print" onsubmit="return confirm('Mark Share (<?= e(format_money($srRow['share_amount'])) ?>) Paid in Cash?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="mark_issue_share_paid">
                                <input type="hidden" name="issue_id" value="<?= (int)$srRow['issue_id'] ?>">
                                <input type="hidden" name="ret_shift_id" value="<?= $useShiftMode && $selectedShift ? (int)$selectedShift['id'] : 0 ?>">
                                <button type="submit" class="btn btn-sm btn-outline-success py-0 px-2">Pay Share</button>
                            </form>
                        <?php else: ?>
                            <span class="badge bg-danger-subtle text-danger">Unpaid</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- 5. Bottom Handover Summary: Total Cash & Total Due (Linked to Detailed Breakdown) -->
<?php
$cashDetailUrl = 'pages/simple_reports.php?tab=cash&from=' . urlencode($reportDate) . '&to=' . urlencode($reportDate);
if ($useShiftMode && $selectedShift) {
    $cashDetailUrl .= '&since=' . urlencode($selectedShift['started_at']) . '&opening=' . urlencode((string)$totals['opening_cash']);
    if (!empty($selectedShift['ended_at'])) {
        $cashDetailUrl .= '&until=' . urlencode($selectedShift['ended_at']);
    }
}
$dueDetailUrl = 'pages/simple_reports.php?tab=due';
?>
<div class="row g-2 g-md-3 mb-3" id="drBottomCashDue">
    <div class="col-6 col-md-4">
        <a href="<?= e(url($cashDetailUrl)) ?>" class="text-decoration-none">
            <div class="bbms-stat-card h-100 border-start border-4 border-success p-3">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small fw-bold text-success"><i class="bi bi-wallet2 me-1"></i>Net Cash in Hand</span>
                    <i class="bi bi-box-arrow-up-right text-muted small"></i>
                </div>
                <div class="fs-3 fw-bold text-dark lh-sm"><?= format_money($totals['net_cash_hand']) ?></div>
                <div class="text-muted mt-1" style="font-size:0.75rem;">View cash receipts &amp; expenses &rarr;</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-4">
        <a href="<?= e(url($cashDetailUrl)) ?>" class="text-decoration-none">
            <div class="bbms-stat-card h-100 border-start border-4 border-info p-3">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small fw-bold text-info-emphasis"><i class="bi bi-bank me-1"></i>Online / Bank</span>
                    <i class="bi bi-box-arrow-up-right text-muted small"></i>
                </div>
                <div class="fs-3 fw-bold text-info-emphasis lh-sm"><?= format_money($totals['bank_in']) ?></div>
                <div class="text-muted mt-1" style="font-size:0.75rem;">Net Bank: <?= format_money((float)$totals['bank_in'] - (float)$totals['bank_refund'] - (float)$totals['bank_out']) ?></div>
            </div>
        </a>
    </div>
    <div class="col-12 col-md-4">
        <a href="<?= e(url($dueDetailUrl)) ?>" class="text-decoration-none">
            <div class="bbms-stat-card h-100 border-start border-4 border-danger p-3">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small fw-bold text-danger"><i class="bi bi-exclamation-circle me-1"></i>Receivable Due (لینے ہیں)</span>
                    <i class="bi bi-box-arrow-up-right text-muted small"></i>
                </div>
                <div class="fs-3 fw-bold text-danger lh-sm"><?= format_money($totals['receivable_due']) ?></div>
                <div class="text-muted mt-1" style="font-size:0.75rem;">Payable Due: <?= format_money($totals['payable_due']) ?> &rarr;</div>
            </div>
        </a>
    </div>
</div>

<?php if ($openShift && !$isClosedShiftView):
    $otherStaff = array_values(array_filter($staffUsers, fn($su) => (int)$su['id'] !== $uid));
    $handoverChoices = !empty($otherStaff) ? $otherStaff : $staffUsers;
?>
<!-- Close Shift & Handover Box (At End of Sheet, Logs Out Current Operator) -->
<div class="bbms-card p-3 mb-3 border border-dark-subtle bg-light-subtle bbms-no-print" id="drCloseShiftBox">
    <div class="fw-bold text-dark mb-1"><i class="bi bi-box-arrow-right text-danger me-2"></i>Close &amp; Handover Shift (شفٹ بند کریں اور اگلے آپریٹر کو ہینڈ اوور کریں)</div>
    <div class="small text-muted mb-2">Select the incoming employee receiving handover. Closing this shift saves your handover snapshot and logs you out so the next operator can log in.</div>
    <form method="post" class="row g-2 align-items-end" onsubmit="return confirm('Close this shift, save handover, and log out?');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="close_shift">
        <input type="hidden" name="shift_id" value="<?= (int)$openShift['id'] ?>">
        <div class="col-12 col-md-4">
            <label class="form-label small fw-semibold mb-1">Handover To (Next Operator) *</label>
            <select name="handover_to" class="form-select form-select-sm" data-searchable="1" required>
                <option value="">-- Select Next Employee / Owner --</option>
                <?php foreach ($handoverChoices as $su): ?>
                <option value="<?= e($su['full_name']) ?>"><?= e($su['full_name']) ?> (<?= e($su['username']) ?>)</option>
                <?php endforeach; ?>
                <option value="Doctor Sahib (Owner)">Doctor Sahib (Owner)</option>
            </select>
        </div>
        <div class="col-12 col-md-5">
            <label class="form-label small fw-semibold mb-1">Shift Note (Optional)</label>
            <input type="text" name="handover_notes" class="form-control form-control-sm" placeholder="Optional note for next shift">
        </div>
        <div class="col-12 col-md-3">
            <button type="submit" class="btn btn-sm btn-dark w-100 fw-semibold"><i class="bi bi-box-arrow-right me-1"></i>Close &amp; Handover Shift</button>
        </div>
    </form>
</div>
<?php endif; ?>

<!-- 6. Collapsed Previous Shift Handover & Attendance Log (Heading only until clicked) -->
<?php else: ?>
<div class="alert alert-light border small text-center py-2 mb-3 bbms-no-print">
    <i class="bi bi-lock me-1 text-primary"></i>
    Click <strong>Start Shift</strong> above to open your live Stock Movement, Consumables, Daily Expense, Lab Summary &amp; Cash Handover Sheet.
</div>
<?php endif; ?>
<?php
$ownerCashInfo = bbms_get_owner_cash_summary($reportDate);
$liveOpenCashPool = 0.0;
if ($openShift && $openShift['shift_date'] === $reportDate) {
    $openSummary = bbms_get_daily_working_summary($reportDate, null, $openShift['started_at'], null, (float)$openShift['opening_cash']);
    $openLab = bbms_lab_get_summary($reportDate, $openShift['started_at'], null, (int)$openShift['id']);
    $openScope = (string)($openShift['dept_scope'] ?? 'All');
    if ($openScope === 'Lab') {
        $liveOpenCashPool = (float)($openLab['totals']['final_amount'] ?? 0);
    } elseif ($openScope === 'Blood Bank') {
        $liveOpenCashPool = (float)($openSummary['totals']['net_cash_hand'] ?? 0);
    } else {
        $liveOpenCashPool = (float)($openSummary['totals']['net_cash_hand'] ?? 0) + (float)($openLab['totals']['final_amount'] ?? 0);
    }
}
$totalDayCounterPool = round($ownerCashInfo['closed_shift_cash'] + $liveOpenCashPool, 2);
$remainingCounterCash = round($totalDayCounterPool - $ownerCashInfo['deposited_cash_day'], 2);
?>
<!-- Owner / Doctor Sahib Cash Handover Khata (ڈاکٹر صاحب / مالک کیش کھاتہ) -->
<div class="bbms-card mb-3 border-success-subtle bbms-no-print" id="drOwnerCashCard">
    <div class="bbms-card-header bg-light">
        <span><i class="bi bi-safe2-fill text-success me-2"></i>Staff Handover &rarr; Doctor Sahib (Owner) Cash Khata (ڈاکٹر صاحب کیش کھاتہ)</span>
        <span class="badge bg-success">All-Time Deposited: <?= format_money($ownerCashInfo['all_time_cash']) ?></span>
    </div>
    <div class="p-3">
        <div class="row g-2 mb-3 text-center small">
            <div class="col-6 col-md-3">
                <div class="border rounded p-2 bg-light">
                    <div class="text-muted">Closed Shifts Cash (<?= e(format_date($reportDate)) ?>)</div>
                    <div class="fw-bold fs-6 text-dark"><?= format_money($ownerCashInfo['closed_shift_cash']) ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="border rounded p-2 bg-light">
                    <div class="text-muted">Active Shift Live Cash</div>
                    <div class="fw-bold fs-6 text-primary"><?= format_money($liveOpenCashPool) ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="border rounded p-2 bg-success-subtle bg-opacity-25 border-success-subtle">
                    <div class="text-success fw-semibold">Given to Doctor Sahib</div>
                    <div class="fw-bold fs-6 text-success"><?= format_money($ownerCashInfo['deposited_cash_day']) ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="border rounded p-2 <?= $remainingCounterCash > 0.01 ? 'bg-warning-subtle' : 'bg-light' ?>">
                    <div class="text-muted fw-semibold">Remaining With Staff</div>
                    <div class="fw-bold fs-6 <?= $remainingCounterCash > 0.01 ? 'text-dark' : 'text-success' ?>"><?= format_money($remainingCounterCash) ?></div>
                </div>
            </div>
        </div>

        <form method="post" class="row g-2 align-items-end mb-3">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="record_owner_deposit">
            <input type="hidden" name="ret_shift_id" value="<?= $useShiftMode && $selectedShift ? (int)$selectedShift['id'] : 0 ?>">
            <input type="hidden" name="shift_id" value="<?= $openShift ? (int)$openShift['id'] : 0 ?>">
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold mb-1">Handed Over By (Staff) *</label>
                <input type="text" name="from_staff_name" class="form-control form-control-sm" value="<?= e($currentUserName) ?>" required>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold mb-1">Given To (Owner / Receiver) *</label>
                <input type="text" name="to_recipient" class="form-control form-control-sm" value="Doctor Sahib (Owner)" required>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">Amount (PKR) *</label>
                <input type="number" step="0.01" min="1" name="deposit_amount" class="form-control form-control-sm fw-bold" value="<?= $remainingCounterCash > 0 ? e(number_format($remainingCounterCash, 2, '.', '')) : '' ?>" placeholder="0" required>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">Mode</label>
                <select name="payment_mode" class="form-select form-select-sm" data-no-search="1">
                    <option value="Cash">Cash</option>
                    <option value="Bank Transfer">Bank Transfer</option>
                </select>
            </div>
            <div class="col-12 col-md-2">
                <button type="submit" class="btn btn-sm btn-success w-100 fw-semibold"><i class="bi bi-check2-circle me-1"></i>Record Handover</button>
            </div>
            <div class="col-12">
                <input type="text" name="deposit_notes" class="form-control form-control-sm" placeholder="Optional note (e.g. Day Blood Bank Fatima + Lab Sneha + Night Samar combined cash handed to Dr Sahib)">
            </div>
        </form>

        <?php if (!empty($ownerCashInfo['recent_deposits'])): ?>
        <div class="table-responsive">
            <table class="table table-sm table-bordered align-middle mb-0 small">
                <thead class="table-light">
                    <tr><th>Slip #</th><th>Date / Time</th><th>From Staff</th><th>To</th><th>Mode</th><th>Proof Status (ڈاکٹر صاحب تصدیق)</th><th class="text-end">Amount</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($ownerCashInfo['recent_deposits'] as $dp):
                        $isVerified = !empty($dp['verified_at']);
                    ?>
                    <tr>
                        <td><code><?= e($dp['handover_code']) ?></code></td>
                        <td class="text-nowrap"><?= e(format_datetime($dp['handover_datetime'])) ?></td>
                        <td class="fw-semibold"><?= e($dp['from_staff_name']) ?></td>
                        <td><?= e($dp['to_recipient']) ?></td>
                        <td><?= e($dp['payment_mode']) ?></td>
                        <td>
                            <?php if ($isVerified): ?>
                                <span class="badge bg-success"><i class="bi bi-patch-check-fill me-1"></i>Received &amp; Verified by <?= e($dp['verified_by_name'] ?: 'Admin') ?></span>
                                <div class="text-muted" style="font-size:0.7rem;"><?= e(format_datetime($dp['verified_at'])) ?></div>
                            <?php else: ?>
                                <span class="badge bg-warning text-dark">Pending Doctor Sahib Confirmation</span>
                            <?php endif; ?>
                            <?php if (!empty($dp['notes'])): ?><div class="text-muted" style="font-size:0.72rem;"><?= e($dp['notes']) ?></div><?php endif; ?>
                        </td>
                        <td class="text-end fw-bold text-success"><?= format_money($dp['amount']) ?></td>
                        <td class="text-nowrap">
                            <div class="d-flex gap-1 align-items-center">
                                <button type="button" class="btn btn-sm btn-outline-dark py-0 px-2"
                                        onclick="window.open('<?= e(url('pages/daily_report.php?owner_slip=' . (int)$dp['id'])) ?>', '_blank', 'width=680,height=600');">
                                    <i class="bi bi-printer"></i> Slip
                                </button>
                                <?php if (is_admin() && !$isVerified): ?>
                                <form method="post" class="d-inline" onsubmit="return confirm('Confirm Doctor Sahib has physically received <?= e(format_money($dp['amount'])) ?> from <?= e($dp['from_staff_name']) ?>?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="verify_owner_deposit">
                                    <input type="hidden" name="deposit_id" value="<?= (int)$dp['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-success py-0 px-2 fw-semibold">Confirm Received</button>
                                </form>
                                <?php endif; ?>
                                <?php if (is_admin()): ?>
                                <form method="post" class="d-inline" onsubmit="return confirm('Void owner deposit <?= e($dp['handover_code']) ?>?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="void_owner_deposit">
                                    <input type="hidden" name="deposit_id" value="<?= (int)$dp['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" title="Void (Admin)"><i class="bi bi-trash"></i></button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<details class="bbms-card mb-3 bbms-no-print" id="drShiftHistoryAccordion">
    <summary class="bbms-card-header" style="cursor:pointer;list-style:none;">
        <span><i class="bi bi-journal-check text-primary me-2"></i>Staff Attendance &amp; Previous Shift Handover Log (گزشتہ شفٹ ہینڈ اوور ریکارڈ)</span>
        <span class="badge bg-light text-dark border"><?= count($shiftHistory) ?> Record<?= count($shiftHistory) === 1 ? '' : 's' ?> &bull; Click to View</span>
    </summary>
    <div class="table-responsive border-top">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
                <tr>
                    <th>Shift #</th>
                    <th>Staff &amp; Attendance</th>
                    <th>Check-In &rarr; Check-Out</th>
                    <th class="text-end">Opening</th>
                    <th class="text-end">Closing Cash</th>
                    <th>Handed Over To</th>
                    <th>Status</th>
                    <th>View</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($shiftHistory as $sh): ?>
                <tr>
                    <td><code><?= e($sh['shift_code']) ?></code></td>
                    <td>
                        <div class="fw-bold"><?= e($sh['staff_name']) ?></div>
                        <span class="badge bg-success-subtle text-success"><?= e($sh['attendance_status'] ?: 'Present') ?></span>
                        <?php if (!empty($sh['shift_slot'])): ?>
                        <div class="text-muted" style="font-size:0.7rem;"><?= e($sh['shift_slot']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><?= e(format_datetime($sh['started_at'])) ?> &rarr; <?= $sh['ended_at'] ? e(date('h:i A', strtotime($sh['ended_at']))) : '<span class="text-primary fw-semibold">On Duty</span>' ?></td>
                    <td class="text-end"><?= format_money($sh['opening_cash']) ?></td>
                    <td class="text-end fw-bold"><?= $sh['status'] === 'Closed' ? format_money($sh['closing_cash']) : 'Live' ?></td>
                    <td><?= $sh['handover_to'] ? e($sh['handover_to']) : '<span class="text-muted">—</span>' ?></td>
                    <td><?= $sh['status'] === 'Open' ? '<span class="badge bg-primary">Open</span>' : '<span class="badge bg-success-subtle text-success">Closed</span>' ?></td>
                    <td>
                        <div class="d-flex gap-1">
                            <a href="<?= e(url('pages/daily_report.php?scope=shift&shift_id=' . (int)$sh['id'])) ?>" class="btn btn-sm btn-outline-dark py-0 px-2">Open</a>
                            <a href="<?= e(url('pages/shift_sheet.php?shift_id=' . (int)$sh['id'])) ?>" class="btn btn-sm btn-primary py-0 px-2 text-nowrap">Print Sheet</a>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($shiftHistory)): ?>
                <tr><td colspan="8" class="text-center text-muted py-4">No shifts recorded yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</details>

<!-- 7. Collapsed Full Date Lookup & Export (Heading only until clicked) -->
<details class="bbms-card mb-3 bbms-no-print" <?= ($scope === 'day') ? 'open' : '' ?>>
    <summary class="bbms-card-header" style="cursor:pointer;list-style:none;">
        <span><i class="bi bi-calendar3 text-secondary me-2"></i>Full Date Lookup &amp; CSV Export</span>
        <span class="small text-muted">Click to Filter by Date / Staff</span>
    </summary>
    <div class="p-3 border-top">
        <form method="get" class="row g-2 align-items-end">
            <input type="hidden" name="scope" value="day">
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold mb-1">Full Date Lookup (DD/MM/YYYY)</label>
                <input type="text" name="date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y', strtotime($reportDate))) ?>" placeholder="DD/MM/YYYY">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold mb-1">Filter by Staff</label>
                <select name="staff_id" class="form-select form-select-sm" data-no-search="1">
                    <option value="0">All Staff Combined</option>
                    <?php foreach ($staffUsers as $su): ?>
                    <option value="<?= (int)$su['id'] ?>" <?= $staffFilter === (int)$su['id'] ? 'selected' : '' ?>><?= e($su['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-6 d-flex gap-2 flex-wrap">
                <button type="submit" class="btn btn-sm btn-blood"><i class="bi bi-funnel me-1"></i>Show Full Date</button>
                <a href="<?= e(url('pages/daily_report.php')) ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-counterclockwise me-1"></i>Current Shift View</a>
                <a href="<?= e(url('pages/daily_report.php?date=' . urlencode($reportDate) . ($staffFilter > 0 ? '&staff_id=' . $staffFilter : '') . '&scope=' . urlencode($scope) . ($selectedShift ? '&shift_id=' . (int)$selectedShift['id'] : '') . '&export=csv')) ?>" class="btn btn-sm btn-outline-success">
                    <i class="bi bi-file-earmark-spreadsheet me-1"></i>CSV
                </a>
            </div>
        </form>
    </div>
</details>

<?php if (!$awaitingShiftStart): ?>
<!-- Print-Only Handover Signature Block -->
<div class="d-none d-print-flex justify-content-between mt-5 pt-4 dr-print-sigs">
    <div class="text-center" style="width:220px;border-top:1px solid #333;padding-top:6px;">Handed Over By (Signature)</div>
    <div class="text-center" style="width:220px;border-top:1px solid #333;padding-top:6px;">Received &amp; Verified By (Signature)</div>
</div>
<?php endif; ?>

<!-- DONORS BUTTON CHOICE MODAL (Find Donor vs Add Donor) -->
<div class="modal fade bbms-no-print" id="drDonorChoiceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold"><i class="bi bi-people-fill text-danger me-2"></i>Donor Options &mdash; <span id="drDonorModalBgLabel" class="text-danger"></span></h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <p class="small text-muted mb-3">Choose whether you want to search registered donors for emergency contact or register/bleed a new donor for this blood group:</p>
                <div class="d-grid gap-2">
                    <?php if (has_perm('emergency_finder.view')): ?>
                    <a href="#" id="drDonorGoFind" class="btn btn-outline-danger text-start p-3">
                        <div class="fw-bold"><i class="bi bi-search-heart me-2"></i>Find Donor (ڈونر تلاش کریں)</div>
                        <div class="small text-muted">Search active contactable donors on Emergency Donor &amp; Blood Finder</div>
                    </a>
                    <?php endif; ?>
                    <?php if (has_perm('donations.create')): ?>
                    <a href="#" id="drDonorGoAdd" class="btn btn-blood text-start p-3">
                        <div class="fw-bold"><i class="bi bi-person-plus-fill me-2"></i>Add Donor (نیا ڈونر درج کریں)</div>
                        <div class="small text-white-50">Open Donor Entry (New Donor) to register or collect blood</div>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$extra_scripts = '<script>
window.addEventListener("pageshow", function(e){
    if (e.persisted) window.location.reload();
});
document.addEventListener("DOMContentLoaded", function(){
    const bgLbl = document.getElementById("drDonorModalBgLabel");
    const goFind = document.getElementById("drDonorGoFind");
    const goAdd = document.getElementById("drDonorGoAdd");
    document.querySelectorAll(".dr-donor-choice-btn").forEach(function(btn){
        btn.addEventListener("click", function(){
            if (bgLbl) bgLbl.textContent = btn.getAttribute("data-bg-label") || "";
            if (goFind) goFind.href = btn.getAttribute("data-find-url") || "#";
            if (goAdd) goAdd.href = btn.getAttribute("data-add-url") || "#";
        });
    });
});
</script>';
include __DIR__ . '/../includes/layout_end.php'; ?>
