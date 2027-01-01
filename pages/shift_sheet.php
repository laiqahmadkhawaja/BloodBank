<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_any_perm(['reports.view', 'inventory.view', 'issues.view']);

bbms_simple_defaults_ensure();
bbms_daily_report_ensure();
bbms_consumables_ensure();
bbms_ensure_issue_donor_overrides_table();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'close_shift') {
    verify_csrf();
    $uid = (int)current_user()['id'];
    try {
        $shiftId = (int)($_POST['shift_id'] ?? 0);
        $handoverTo = trim((string)($_POST['handover_to'] ?? ''));
        $notes = trim((string)($_POST['handover_notes'] ?? ''));
        if ($handoverTo === '') {
            $handoverTo = 'Next Shift / Owner';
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
        redirect('pages/shift_sheet.php');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'record_owner_cash_sheet') {
    verify_csrf();
    require_any_perm(['finance.create', 'reports.view']);
    $recAmt = (float)($_POST['amount'] ?? 0);
    $recMode = trim((string)($_POST['payment_method'] ?? 'Cash'));
    $recDate = bbms_parse_date((string)($_POST['handover_date'] ?? ''), date('Y-m-d')) ?: date('Y-m-d');
    $recNote = trim((string)($_POST['notes'] ?? ''));
    $retDate = trim((string)($_POST['ret_date'] ?? date('d/m/Y')));
    $retMode = trim((string)($_POST['ret_filter'] ?? 'full_day'));
    try {
        $recRow = bbms_record_owner_cash_handover($recAmt, 'Doctor Sahib (Owner)', $recMode, $recNote, (int)current_user()['id'], null, (string)(current_user()['full_name'] ?? ''), $recDate);
        set_flash('success', "Received " . format_money($recRow['amount']) . " ({$recMode}) recorded for " . format_date($recDate) . " [{$recRow['handover_code']}].");
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
    }
    redirect('pages/shift_sheet.php?date=' . urlencode($retDate) . '&shift_filter=' . urlencode($retMode));
}

$todayStr = date('Y-m-d');
$viewDate = bbms_parse_date((string)($_GET['date'] ?? ''), $todayStr) ?: $todayStr;
$rawDateTo = trim((string)($_GET['date_to'] ?? ''));
$dateTo = $rawDateTo !== '' ? (bbms_parse_date($rawDateTo, $viewDate) ?: $viewDate) : $viewDate;
if ($dateTo < $viewDate) {
    $tmpD = $viewDate;
    $viewDate = $dateTo;
    $dateTo = $tmpD;
}
$allowedModes = ['full_day', 'morning', 'night', 'auto_12h', 'auto_6h', 'auto_daily'];
$rawShiftFilter = (string)($_GET['shift_filter'] ?? 'full_day');
$shiftFilter = in_array($rawShiftFilter, $allowedModes, true) ? $rawShiftFilter : 'full_day';
$isAutoBlockMode = in_array($shiftFilter, ['auto_12h', 'auto_6h', 'auto_daily'], true);
$explicitShiftId = (int)($_GET['shift_id'] ?? 0);
if ($isAutoBlockMode) {
    $explicitShiftId = 0;
    $maxTo = date('Y-m-d', strtotime($viewDate . ' +13 days'));
    if ($dateTo > $maxTo) {
        $dateTo = $maxTo;
    }
}

$autoBlocks = [];
$blockGrand = [
    'in' => 0, 'out' => 0, 'discard' => 0, 'pending' => 0,
    'billed' => 0.0, 'cash_in' => 0.0, 'bank_in' => 0.0, 'due' => 0.0, 'cash_out' => 0.0,
    'due_received' => 0.0, 'due_received_cash' => 0.0, 'due_received_bank' => 0.0,
];
$hideEmptyBlocks = !empty($_GET['hide_empty']);

if ($isAutoBlockMode) {
    $schedules = bbms_get_shift_schedules();
    $mStart = $schedules['morning']['start'] ?? '08:00';
    $mEnd = $schedules['morning']['end'] ?? '20:00';
    $nStart = $schedules['night']['start'] ?? '20:00';
    $nEnd = $schedules['night']['end'] ?? '08:00';

    $blockDefs = [];
    $cursor = $viewDate;
    while ($cursor <= $dateTo) {
        $nextDay = date('Y-m-d', strtotime($cursor . ' +1 day'));
        if ($shiftFilter === 'auto_12h') {
            $blockDefs[] = [
                'date' => $cursor,
                'title' => format_date($cursor) . ' — Day (12h)',
                'sub' => date('h:i A', strtotime($mStart)) . ' – ' . date('h:i A', strtotime($mEnd)),
                'since' => $cursor . ' ' . $mStart . ':00',
                'until' => date('Y-m-d H:i:s', strtotime($cursor . ' ' . $mEnd . ':00') - 1),
            ];
            $blockDefs[] = [
                'date' => $cursor,
                'title' => format_date($cursor) . ' — Night (12h)',
                'sub' => date('h:i A', strtotime($nStart)) . ' – ' . date('h:i A', strtotime($nEnd)) . ' (next day)',
                'since' => $cursor . ' ' . $nStart . ':00',
                'until' => date('Y-m-d H:i:s', strtotime($nextDay . ' ' . $nEnd . ':00') - 1),
            ];
        } elseif ($shiftFilter === 'auto_6h') {
            $slots = [
                ['00:00:00', '05:59:59', 'Slot 1 (12AM – 6AM)'],
                ['06:00:00', '11:59:59', 'Slot 2 (6AM – 12PM)'],
                ['12:00:00', '17:59:59', 'Slot 3 (12PM – 6PM)'],
                ['18:00:00', '23:59:59', 'Slot 4 (6PM – 12AM)'],
            ];
            foreach ($slots as [$st, $en, $lbl]) {
                $blockDefs[] = [
                    'date' => $cursor,
                    'title' => format_date($cursor) . ' — ' . $lbl,
                    'sub' => date('h:i A', strtotime($st)) . ' – ' . date('h:i A', strtotime($en)),
                    'since' => $cursor . ' ' . $st,
                    'until' => $cursor . ' ' . $en,
                ];
            }
        } else {
            $blockDefs[] = [
                'date' => $cursor,
                'title' => format_date($cursor) . ' — Full Day',
                'sub' => '12:00 AM – 11:59 PM',
                'since' => $cursor . ' 00:00:00',
                'until' => $cursor . ' 23:59:59',
            ];
        }
        $cursor = $nextDay;
    }

    $stockNow = bbms_get_current_stock_snapshot();
    $rangeSince = $blockDefs[0]['since'];
    $rangeUntil = $blockDefs[count($blockDefs) - 1]['until'];
    $nowStr = date('Y-m-d H:i:s');
    $effectiveRangeUntil = $rangeUntil > $nowStr ? $nowStr : $rangeUntil;

    $rangeSummary = bbms_get_daily_working_summary($viewDate, null, $rangeSince, $effectiveRangeUntil, 0.0);
    $rangeSnaps = bbms_resolve_window_stock_snaps($stockNow, null, null, $rangeSummary['group_movement'] ?? [], $effectiveRangeUntil);
    $runningSnap = $rangeSnaps['open'];

    $consumableItems = bbms_get_consumables();
    $rangeConsMov = bbms_get_consumables_window_summary($consumableItems, $rangeSummary['consumable_movements'] ?? [], $effectiveRangeUntil);
    $runningCons = [];
    foreach ($consumableItems as $ci) {
        $cid = (int)$ci['id'];
        $runningCons[$cid] = (int)($rangeConsMov[$cid]['open'] ?? $ci['quantity']);
    }

    foreach ($blockDefs as $def) {
        if ($def['since'] > $nowStr) {
            continue;
        }
        $bUntil = $def['until'] > $nowStr ? $nowStr : $def['until'];
        $bSum = bbms_get_daily_working_summary($def['date'], null, $def['since'], $bUntil, 0.0);
        $bLog = bbms_build_shift_chronological_log($bSum);
        $bTot = $bSum['totals'];
        $bGm = $bSum['group_movement'] ?? [];

        $bOpen = $runningSnap;
        $bClose = ['groups' => [], 'ffp' => 0, 'total_ready' => 0];
        $sumReady = 0;
        foreach (get_blood_groups() as $bg) {
            $val = max(0, (int)($bOpen['groups'][$bg] ?? 0) + (int)($bGm[$bg]['in'] ?? 0) - (int)($bGm[$bg]['out'] ?? 0) - (int)($bGm[$bg]['discard'] ?? 0));
            $bClose['groups'][$bg] = $val;
            $sumReady += $val;
        }
        $bClose['ffp'] = max(0, (int)($bOpen['ffp'] ?? 0) + (int)($bGm['FFP']['in'] ?? 0) - (int)($bGm['FFP']['out'] ?? 0) - (int)($bGm['FFP']['discard'] ?? 0));
        $bClose['total_ready'] = $sumReady + $bClose['ffp'];
        $runningSnap = $bClose;

        // Chain consumables Opening -> Closing across blocks
        $bConsOpen = $runningCons;
        $bConsClose = $runningCons;
        foreach ($bSum['consumable_movements'] ?? [] as $cm) {
            $cid = (int)$cm['consumable_id'];
            if (isset($bConsClose[$cid])) {
                $bConsClose[$cid] = max(0, $bConsClose[$cid] + (int)$cm['qty_change']);
            }
        }
        $runningCons = $bConsClose;

        $staffSet = [];
        foreach ($bLog as $lr) {
            $sn = trim((string)($lr['staff'] ?? ''));
            if ($sn !== '' && $sn !== 'Staff') {
                $staffSet[$sn] = true;
            }
        }
        $staffList = !empty($staffSet) ? implode(', ', array_keys($staffSet)) : '—';

        $blockGrand['in'] += (int)$bTot['bags_in'];
        $blockGrand['out'] += (int)$bTot['bags_out'];
        $blockGrand['discard'] += (int)$bTot['bags_discarded'];
        $blockGrand['pending'] += (int)($bTot['bags_in_pending_window'] ?? 0);
        $blockGrand['billed'] += (float)$bTot['sales_billed'];
        $blockGrand['cash_in'] += (float)$bTot['cash_in'];
        $blockGrand['bank_in'] += (float)$bTot['bank_in'];
        $blockGrand['due'] += (float)$bTot['receivable_due'];
        $blockGrand['cash_out'] += (float)$bTot['cash_out'] + (float)$bTot['cash_refund'];
        $blockGrand['due_received'] += (float)($bTot['due_received'] ?? 0);
        $blockGrand['due_received_cash'] += (float)($bTot['due_received_cash'] ?? 0);
        $blockGrand['due_received_bank'] += (float)($bTot['due_received_bank'] ?? 0);

        if ($hideEmptyBlocks && empty($bLog) && (int)$bTot['bags_in'] === 0 && (int)$bTot['bags_out'] === 0 && (int)$bTot['bags_discarded'] === 0 && (int)($bTot['bags_in_pending_window'] ?? 0) === 0) {
            continue;
        }

        $autoBlocks[] = [
            'def' => $def,
            'until_effective' => $bUntil,
            'summary' => $bSum,
            'totals' => $bTot,
            'gm' => $bGm,
            'log' => $bLog,
            'open' => $bOpen,
            'close' => $bClose,
            'cons_open' => $bConsOpen,
            'cons_close' => $bConsClose,
            'staff' => $staffList,
        ];
    }

    $sinceDt = $rangeSince;
    $untilDt = $effectiveRangeUntil;
    $modeLabel = $shiftFilter === 'auto_12h' ? 'Auto 12-Hour Blocks (2/day)' : ($shiftFilter === 'auto_6h' ? 'Auto 6-Hour Blocks (4/day)' : 'Daily Register Blocks (1/day)');
    $resolved = [
        'date' => $viewDate,
        'filter' => $shiftFilter,
        'label' => $modeLabel . ' • ' . format_date($viewDate) . ($dateTo !== $viewDate ? ' → ' . format_date($dateTo) : ''),
        'staff_summary' => 'Auto from User Logins',
        'opening_cash' => 0.0,
        'shift_id' => 0,
        'matched_shifts' => [],
    ];
    $summary = $rangeSummary;
    $totals = $rangeSummary['totals'];
    $openSnap = $rangeSnaps['open'];
    $closeSnap = $runningSnap;
    $matchedShifts = [];
    $chronologicalRows = [];
    $consShiftMov = [];
    $lt = [];
    $netBankBalance = round((float)$totals['bank_in'] - (float)$totals['bank_refund'] - (float)$totals['bank_out'], 2);
    $combinedFinalCash = (float)$totals['net_cash_hand'];
    $combinedNetBank = $netBankBalance;
} else {
    $resolved = bbms_resolve_shift_report_scope($viewDate, $shiftFilter, $explicitShiftId);
    $viewDate = $resolved['date'];
    $shiftFilter = $resolved['filter'];
    $sinceDt = $resolved['since_dt'];
    $untilDt = $resolved['until_dt'];
    $matchedShifts = $resolved['matched_shifts'];

    $summary = bbms_get_daily_working_summary(
        $viewDate,
        null,
        $sinceDt,
        $untilDt,
        (float)$resolved['opening_cash']
    );
    $totals = $summary['totals'];
    $chronologicalRows = array_values(array_filter(
        bbms_build_shift_chronological_log($summary),
        fn($r) => ($r['type'] ?? '') !== 'PEND'
    ));

    $stockNow = bbms_get_current_stock_snapshot();
    $snaps = bbms_resolve_window_stock_snaps(
        $stockNow,
        $resolved['opening_stock_json'] ?? null,
        $resolved['closing_stock_json'] ?? null,
        $summary['group_movement'] ?? [],
        $untilDt
    );
    $openSnap = $snaps['open'];
    $closeSnap = $snaps['close'];

    $consumableItems = bbms_get_consumables();
    $consShiftMov = bbms_get_consumables_window_summary($consumableItems, $summary['consumable_movements'] ?? [], $untilDt);

    $labSummary = bbms_lab_get_summary($viewDate, $sinceDt, $untilDt, $resolved['shift_id'] > 0 ? $resolved['shift_id'] : null);
    $lt = $labSummary['totals'] ?? [];

    $netBankBalance = round((float)$totals['bank_in'] - (float)$totals['bank_refund'] - (float)$totals['bank_out'], 2);
    $grossCollected = round((float)$totals['cash_in'] + (float)$totals['bank_in'], 2);
    $combinedFinalCash = round((float)$totals['net_cash_hand'] + (float)($lt['final_amount'] ?? 0), 2);
    $combinedNetBank = round($netBankBalance + (float)($lt['online_net'] ?? ($lt['online_received'] ?? 0)), 2);
}
$centerTitle = bbms_center_title();
$sheetFileSafe = preg_replace('/[^A-Za-z0-9_-]+/', '_', $viewDate . '_' . $shiftFilter);

$waLines = [
    '*' . $centerTitle . '*',
    'SHIFT / FULL-DAY REGISTER (' . format_date($viewDate) . ')',
    $resolved['label'],
    'Staff On Duty: ' . $resolved['staff_summary'],
    'Stock: Open ' . (int)($openSnap['total_ready'] ?? 0) . ' | In +' . (int)$totals['bags_in'] . ' | Out -' . (int)$totals['bags_out'] . ' | Ready ' . (int)($closeSnap['total_ready'] ?? 0),
    'Billed: ' . format_money($totals['sales_billed']) . ' | Due: ' . format_money($totals['receivable_due']) . (((float)($totals['due_received'] ?? 0) > 0) ? ' | Due Received: ' . format_money($totals['due_received']) : '') . ' | Online/Bank: ' . format_money($totals['bank_in']),
    'Remaining Cash in Hand: ' . format_money($totals['net_cash_hand']),
];
$waMsg = implode("\n", $waLines);
$waHref = 'https://wa.me/?text=' . rawurlencode($waMsg);

$page_title = 'Shift & Full-Day Register Sheet (مکمل شفٹ رجسٹر)';
$page_subtitle = 'Opening Stock, Chronological Entries with Consumables, and Net Cash / Online / Due Summary';
$breadcrumbs = [['label' => 'Daily Stock Report', 'url' => url('pages/daily_report.php')], ['label' => 'Shift Register Sheet']];
$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<a href="' . e(url('pages/daily_report.php?scope=' . ($explicitShiftId > 0 ? 'shift&shift_id=' . $explicitShiftId : 'day&date=' . urlencode($viewDate) . '&shift_filter=' . urlencode($shiftFilter)))) . '" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to Daily Control</a>'
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark fw-semibold"><i class="bi bi-printer me-1"></i>Print Register Sheet</button>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>
<style>
@page { size: A4 portrait; margin: 5mm 6mm; }
#ssPrintHeader, #ssOpeningStrip, #ssSectionStock, #ssSectionLog, #ssClosingStockStrip, #ssSectionFinance, #ssPrintSigs {
    color: #000 !important;
}
#ssPrintHeader *, #ssOpeningStrip *, #ssSectionStock *, #ssSectionLog *, #ssClosingStockStrip *, #ssSectionFinance *, #ssPrintSigs * {
    color: #000 !important;
}
#ssPrintHeader .badge.bg-dark,
#ssOpeningStrip .badge.bg-dark,
#ssSectionStock .badge.bg-dark,
#ssClosingStockStrip .badge.bg-success,
#ssSectionFinance .badge.bg-success {
    background: #fff !important;
    color: #000 !important;
    border: 1.2px solid #000 !important;
    font-weight: 700 !important;
}
#ssSectionLog .badge,
#ssSectionFinance .badge {
    background: #fff !important;
    color: #000 !important;
    border: 1px solid #222 !important;
    font-weight: 700 !important;
}
.bbms-pdf-landscape #ssPrintHeader,
.bbms-pdf-landscape #ssOpeningStrip .bbms-card,
.bbms-pdf-landscape #ssSectionStock .bbms-card,
.bbms-pdf-landscape #ssSectionLog,
.bbms-pdf-landscape #ssClosingStockStrip .bbms-card,
.bbms-pdf-landscape #ssSectionFinance .bbms-card { margin-bottom: 4px !important; box-shadow: none !important; border-color: #222 !important; }
.bbms-pdf-landscape #ssPrintHeader { padding: 4px 8px !important; font-size: 10px !important; }
.bbms-pdf-landscape #ssPrintHeader h5 { font-size: 14px !important; color: #000 !important; }
.bbms-pdf-landscape .bbms-card-header { padding: 3px 6px !important; font-size: 10px !important; color: #000 !important; border-color: #222 !important; }
.bbms-pdf-landscape #ssSectionStock { display: grid !important; grid-template-columns: 1.32fr 1fr !important; gap: 6px !important; margin: 0 0 4px 0 !important; }
.bbms-pdf-landscape #ssSectionStock > [class*="col-"] { width: 100% !important; max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
.bbms-pdf-landscape #ssSectionFinance { display: grid !important; grid-template-columns: 1.15fr 1fr !important; gap: 6px !important; margin: 0 !important; }
.bbms-pdf-landscape #ssSectionFinance > .col-md-7,
.bbms-pdf-landscape #ssSectionFinance > .col-md-5 { width: 100% !important; max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
.bbms-pdf-landscape #ssSectionFinance > .col-12 { grid-column: 1 / -1 !important; width: 100% !important; max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
.bbms-pdf-landscape #ssOpeningStrip table th, .bbms-pdf-landscape #ssOpeningStrip table td,
.bbms-pdf-landscape #ssClosingStockStrip table th, .bbms-pdf-landscape #ssClosingStockStrip table td,
.bbms-pdf-landscape #ssStockTable th, .bbms-pdf-landscape #ssStockTable td,
.bbms-pdf-landscape #ssConsTable th, .bbms-pdf-landscape #ssConsTable td,
.bbms-pdf-landscape #ssLogTable th, .bbms-pdf-landscape #ssLogTable td,
.bbms-pdf-landscape #ssFinanceTable th, .bbms-pdf-landscape #ssFinanceTable td,
.bbms-pdf-landscape #ssSectionFinance table th, .bbms-pdf-landscape #ssSectionFinance table td { padding: 2px 4px !important; font-size: 9.5px !important; line-height: 1.2 !important; border-color: #000 !important; color: #000 !important; font-weight: 500; }
.bbms-pdf-landscape th { font-weight: 700 !important; }
.bbms-pdf-landscape #ssLogTable .badge { font-size: 8.5px !important; padding: 1px 4px !important; }
@media print {
    html, body { font-size: 10px !important; color: #000 !important; background: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .bbms-shell, .bbms-main, .bbms-content { display: block !important; margin: 0 !important; padding: 0 !important; animation: none !important; opacity: 1 !important; transform: none !important; }
    #ssPrintHeader { padding: 4px 8px !important; margin-bottom: 4px !important; font-size: 10px !important; }
    #ssPrintHeader h5 { font-size: 14px !important; color: #000 !important; }
    .bbms-card-header { padding: 3px 6px !important; font-size: 10px !important; color: #000 !important; border-color: #000 !important; }
    #ssOpeningStrip, #ssClosingStockStrip { break-inside: avoid; page-break-inside: avoid; }
    #ssSectionStock { display: none !important; }
    #ssSectionFinance { display: grid !important; grid-template-columns: 1.15fr 1fr !important; gap: 6px !important; margin: 0 !important; break-inside: avoid; page-break-inside: avoid; }
    #ssSectionFinance > .col-md-7,
    #ssSectionFinance > .col-md-5 { width: 100% !important; max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
    #ssSectionFinance > .col-12 { grid-column: 1 / -1 !important; width: 100% !important; max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
    #ssOpeningStrip table th, #ssOpeningStrip table td,
    #ssClosingStockStrip table th, #ssClosingStockStrip table td,
    #ssStockTable th, #ssStockTable td,
    #ssConsTable th, #ssConsTable td,
    #ssLogTable th, #ssLogTable td,
    #ssFinanceTable th, #ssFinanceTable td,
    #ssSectionFinance table th, #ssSectionFinance table td { padding: 2px 4px !important; font-size: 9.5px !important; line-height: 1.2 !important; border-color: #000 !important; color: #000 !important; font-weight: 500; }
    #ssSectionStock th, #ssSectionLog th, #ssSectionFinance th { font-weight: 700 !important; }
    #ssLogTable .badge { font-size: 8.5px !important; padding: 1px 4px !important; }
    .bbms-card { margin-bottom: 4px !important; box-shadow: none !important; border-color: #000 !important; }
    #ssPrintSigs { margin-top: 8px !important; padding-top: 4px !important; font-size: 10px !important; color: #000 !important; }
}
</style>

<!-- Search by Date / Range & Register Mode Bar -->
<div class="bbms-card p-3 mb-3 bbms-no-print">
    <form method="get" class="row g-2 align-items-end">
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">From Date</label>
            <input type="text" name="date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y', strtotime($viewDate))) ?>" required>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">To Date <span class="text-muted fw-normal">(Blocks)</span></label>
            <input type="text" name="date_to" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y', strtotime($dateTo))) ?>">
        </div>
        <div class="col-12 col-md-3">
            <label class="form-label small fw-semibold mb-1">Register Mode / Shift</label>
            <select name="shift_filter" class="form-select form-select-sm" data-no-search="1" onchange="this.form.submit()">
                <option value="full_day" <?= $shiftFilter === 'full_day' ? 'selected' : '' ?>>Full Day (Single Sheet)</option>
                <option value="morning" <?= $shiftFilter === 'morning' ? 'selected' : '' ?>>Morning Shift (08:00 AM - 08:00 PM)</option>
                <option value="night" <?= $shiftFilter === 'night' ? 'selected' : '' ?>>Night Shift (08:00 PM - 08:00 AM)</option>
                <option value="auto_12h" <?= $shiftFilter === 'auto_12h' ? 'selected' : '' ?>>Auto 12-Hour Blocks (2 / Day)</option>
                <option value="auto_6h" <?= $shiftFilter === 'auto_6h' ? 'selected' : '' ?>>Auto 6-Hour Blocks (4 / Day)</option>
                <option value="auto_daily" <?= $shiftFilter === 'auto_daily' ? 'selected' : '' ?>>Daily Register Blocks (Date Range)</option>
            </select>
        </div>
        <div class="col-6 col-md-2 d-flex align-items-center gap-2">
            <button type="submit" class="btn btn-sm btn-blood flex-fill fw-semibold"><i class="bi bi-search me-1"></i>Load</button>
        </div>
        <div class="col-6 col-md-3 text-md-end">
            <?php if ($isAutoBlockMode): ?>
            <label class="form-check-label small me-2">
                <input type="checkbox" class="form-check-input me-1" name="hide_empty" value="1" <?= $hideEmptyBlocks ? 'checked' : '' ?> onchange="this.form.submit()">Hide empty blocks
            </label>
            <div class="text-muted" style="font-size:0.72rem;"><?= count($autoBlocks) ?> Block(s) &bull; Max 14 days</div>
            <?php else: ?>
            <div class="small fw-semibold text-primary"><i class="bi bi-person-badge me-1"></i>Staff On Duty: <span class="text-dark"><?= e($resolved['staff_summary']) ?></span></div>
            <div class="text-muted" style="font-size:0.72rem;">Window: <?= e(format_datetime($sinceDt)) ?> &rarr; <?= $untilDt ? e(format_datetime($untilDt)) : 'Live Now' ?></div>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- Printable Register Header -->
<div class="bbms-card p-2 px-3 mb-2 border-dark-subtle" id="ssPrintHeader">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
        <div class="d-flex align-items-center gap-2">
            <?php $ssLogoUrl = bbms_logo_url(); if ($ssLogoUrl !== ''): ?>
            <img src="<?= e($ssLogoUrl) ?>" alt="Logo" style="max-height:38px;max-width:56px;object-fit:contain;flex-shrink:0;">
            <?php endif; ?>
            <div>
                <h5 class="fw-bold mb-0"><?= e($centerTitle) ?> &mdash; Shift &amp; Full-Day Register Sheet</h5>
                <div class="small text-muted">
                    Date: <strong class="text-dark"><?= e(format_date($viewDate)) ?></strong> &bull;
                    Scope: <strong class="text-primary"><?= e($resolved['label']) ?></strong> &bull;
                    Opening Cash: <strong class="text-dark"><?= format_money($totals['opening_cash']) ?></strong>
                </div>
            </div>
        </div>
        <div class="text-md-end small">
            <div><strong>On-Duty Staff:</strong> <?= e($resolved['staff_summary']) ?></div>
            <?php if (!empty($matchedShifts)): ?>
            <div class="text-muted">
                <?php foreach ($matchedShifts as $idx => $ms): ?>
                    <?= $idx > 0 ? ' | ' : '' ?><code><?= e($ms['shift_code']) ?></code> (<?= e($ms['status']) ?><?= !empty($ms['dept_scope']) && $ms['dept_scope'] !== 'All' ? ' · ' . e($ms['dept_scope']) : '' ?><?= $ms['handover_to'] ? ' &rarr; ' . e($ms['handover_to']) : '' ?>)
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php
    $frozenClosedShift = ($explicitShiftId > 0 && count($matchedShifts) === 1 && ($matchedShifts[0]['status'] ?? '') === 'Closed') ? $matchedShifts[0] : null;
    if ($frozenClosedShift):
    ?>
    <div class="mt-2 pt-2 border-top d-flex flex-wrap justify-content-between align-items-center gap-2 small">
        <span class="fw-bold"><i class="bi bi-lock-fill me-1"></i>LOCKED FINAL HANDOVER RECEIPT (FIXED):</span>
        <span>
            Cash In: <strong><?= format_money($frozenClosedShift['cash_in_total']) ?></strong> &bull;
            Cash Out: <strong><?= format_money($frozenClosedShift['cash_out_total']) ?></strong> &bull;
            Final Handed Over Cash: <strong><?= format_money($frozenClosedShift['closing_cash']) ?></strong> &bull;
            Handed Over To: <strong><?= e($frozenClosedShift['handover_to'] ?: '—') ?></strong> &bull;
            Closed: <strong><?= e(format_datetime($frozenClosedShift['ended_at'])) ?></strong>
        </span>
    </div>
    <?php endif; ?>
</div>

<?php if ($isAutoBlockMode): ?>
<!-- Auto Copybook Register Blocks (6-Hour / 12-Hour / Daily Date-Range) -->
<div id="ssAutoBlocksContainer">
    <?php foreach ($autoBlocks as $bIdx => $blk):
        $bDef = $blk['def'];
        $bTot = $blk['totals'];
        $bGm = $blk['gm'];
        $bOpen = $blk['open'];
        $bClose = $blk['close'];
        $bLog = $blk['log'];
        $bNetBank = round((float)$bTot['bank_in'] - (float)$bTot['bank_refund'] - (float)$bTot['bank_out'], 2);
    ?>
    <div class="bbms-card mb-3 border-dark-subtle" style="break-inside:avoid;page-break-inside:avoid;">
        <div class="bbms-card-header py-1 px-2 small fw-bold bg-dark text-white d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>
                <i class="bi bi-journal-text me-1"></i>Block <?= $bIdx + 1 ?>: <?= e($bDef['title']) ?>
                <span class="fw-normal opacity-75 ms-1">(<?= e($bDef['sub']) ?>)</span>
            </span>
            <span class="fw-normal">
                Staff: <strong><?= e($blk['staff']) ?></strong> &bull;
                Open: <strong><?= (int)($bOpen['total_ready'] ?? 0) ?></strong> &bull;
                In: <strong>+<?= (int)$bTot['bags_in'] ?></strong> &bull;
                Out: <strong>-<?= (int)$bTot['bags_out'] ?></strong>
                <?= (int)$bTot['bags_discarded'] > 0 ? ' &bull; Discard: <strong>-' . (int)$bTot['bags_discarded'] . '</strong>' : '' ?>
                <?= (int)($bTot['bags_in_pending_window'] ?? 0) > 0 ? ' &bull; Side/Pending: <strong>' . (int)$bTot['bags_in_pending_window'] . '</strong>' : '' ?>
                &bull; Close: <strong><?= (int)($bClose['total_ready'] ?? 0) ?></strong>
            </span>
        </div>

        <?php
            $bPendBatches = (int)($bTot['bags_in_pending_window'] ?? 0) > 0
                ? bbms_group_pending_by_supplier($blk['summary']['pending_in_rows'] ?? [])
                : [];
        ?>
        <!-- TOP: Single-line Opening Stock + Conditional Pending/Side Stock -->
        <div class="table-responsive">
            <table class="table table-sm table-bordered text-center align-middle mb-0 small" data-no-sort="1">
                <thead class="table-light">
                    <tr>
                        <th class="text-start" style="width:155px;">Stock</th>
                        <?php foreach (get_blood_groups() as $bg): ?><th class="text-danger"><?= e(format_blood_group($bg)) ?></th><?php endforeach; ?>
                        <th class="text-info-emphasis">FFP</th>
                        <th>Total</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="fw-bold">
                        <td class="text-start bg-light">Opening Stock</td>
                        <?php foreach (get_blood_groups() as $bg): ?><td><?= (int)($bOpen['groups'][$bg] ?? 0) ?></td><?php endforeach; ?>
                        <td><?= (int)($bOpen['ffp'] ?? 0) ?></td>
                        <td class="table-secondary"><?= (int)($bOpen['total_ready'] ?? 0) ?></td>
                    </tr>
                    <?php if (!empty($consumableItems)): ?>
                    <tr style="font-size:0.78rem;">
                        <td colspan="<?= count(get_blood_groups()) + 3 ?>" class="text-start py-1 px-2 bg-light-subtle">
                            <strong class="me-2 text-primary-emphasis"><i class="bi bi-box2-heart me-1"></i>Opening Consumables:</strong>
                            <?php foreach ($consumableItems as $ci):
                                $cid = (int)$ci['id'];
                                $cVal = (int)($blk['cons_open'][$cid] ?? 0);
                            ?>
                            <span class="badge bg-white text-dark border me-1 mb-1 fw-normal">
                                <?= e(str_replace(' Kit', '', $ci['item_name'])) ?>: <strong><?= $cVal ?></strong>
                            </span>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php if (!empty($bPendBatches)): ?>
                    <tr class="table-warning" style="font-size:0.9rem;">
                        <td colspan="<?= count(get_blood_groups()) + 3 ?>" class="text-start py-2 px-3">
                            <strong class="me-2"><i class="bi bi-layers me-1"></i>Pending / Side Stock (Not in Ready):</strong>
                            <?php foreach ($bPendBatches as $pb):
                                $gParts = [];
                                foreach ($pb['groups'] as $gLbl => $gCnt) {
                                    $gParts[] = $gCnt . ' ' . $gLbl;
                                }
                            ?>
                            <a href="<?= e(url('pages/pending_stock.php?supplier=' . urlencode($pb['supplier']))) ?>" class="badge bg-white text-dark border border-warning border-2 me-2 mb-1 px-2 py-1 fw-semibold text-decoration-none" style="font-size:0.86rem;" title="Open Pending Stock Batches for <?= e($pb['supplier']) ?>">
                                <strong><?= e($pb['supplier']) ?> (<?= (int)$pb['total'] ?>):</strong> <?= e(implode(', ', $gParts)) ?> <i class="bi bi-box-arrow-up-right ms-1 small text-muted"></i>
                            </a>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php
            $bLogClean = array_values(array_filter($bLog, fn($r) => ($r['type'] ?? '') !== 'PEND'));
        ?>
        <!-- MIDDLE: Entries in this Block (Pending rows already summarized in yellow banner above/below) -->
        <?php if (!empty($bLogClean)): ?>
        <div class="table-responsive">
            <table class="table table-sm table-bordered table-hover align-middle mb-0 small" data-no-sort="1" style="font-size:0.8rem;">
                <thead class="table-light">
                    <tr>
                        <th style="width:28px;">#</th>
                        <th>Time</th>
                        <th>Type</th>
                        <th>Ref / Bag</th>
                        <th>Patient / Party / Source</th>
                        <th>Group / Donor / Bag No</th>
                        <th class="text-end">Billed</th>
                        <th class="text-end">Paid / In</th>
                        <th class="text-end">Due</th>
                        <th>Staff</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($bLogClean as $li => $row):
                        $bGroupDisp = (string)($row['group_display'] ?? $row['bag_detail'] ?? '—');
                        $bBagDisp = (string)($row['bag_display'] ?? '');
                        $bDonorDisp = (string)($row['donor'] ?? '');
                    ?>
                    <tr>
                        <td class="text-muted"><?= $li + 1 ?></td>
                        <td class="text-nowrap"><?= e(date('h:i A', strtotime($row['sort_dt']))) ?></td>
                        <td><span class="badge <?= e($row['badge_cls']) ?>"><?= e($row['type_label']) ?></span></td>
                        <td><code><?= e($row['ref']) ?></code></td>
                        <td><?php
                            $ptRaw1 = trim((string)($row['party'] ?? ''));
                            $ptSkip1 = ($ptRaw1 === '' || $ptRaw1 === '—' || stripos($ptRaw1, 'Returned / Cancelled') !== false || stripos($ptRaw1, 'Discard') !== false || stripos($ptRaw1, 'Lab Expense') !== false);
                            $ptUrl1 = url('pages/party_ledger.php?mode=party&party=' . urlencode($ptRaw1));
                        ?><?php if (!$ptSkip1): ?><a href="<?= e($ptUrl1) ?>" target="_blank" rel="noopener" class="text-decoration-none text-reset"><strong><?= e($row['party']) ?></strong></a><?php else: ?><strong><?= e($row['party']) ?></strong><?php endif; ?><?= $row['party_sub'] !== '' ? ' <span class="text-muted">(' . e($row['party_sub']) . ')</span>' : '' ?></td>
                        <td>
                            <div class="fw-semibold"><?= e($bGroupDisp) ?></div>
                            <?= ($bDonorDisp !== '' && $bDonorDisp !== '—') ? '<div class="text-muted" style="font-size:0.7rem;">Donor: ' . e($bDonorDisp) . '</div>' : '' ?>
                            <?= $bBagDisp !== '' ? '<div class="text-muted" style="font-size:0.7rem;">' . e($bBagDisp) . '</div>' : '' ?>
                        </td>
                        <td class="text-end"><?= $row['amount_total'] > 0 ? format_money($row['amount_total']) : '—' ?></td>
                        <td class="text-end fw-semibold <?= $row['amount_paid'] < 0 ? 'text-danger' : 'text-success' ?>"><?= $row['amount_paid'] != 0 ? format_money($row['amount_paid']) : '—' ?></td>
                        <td class="text-end fw-bold <?= $row['amount_due'] > 0 ? 'text-primary' : 'text-muted' ?>"><?= $row['amount_due'] > 0 ? format_money($row['amount_due']) : '—' ?></td>
                        <td><?= e($row['staff']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="px-2 py-1 text-muted small fst-italic border-top">No entries in this block — stock carried forward unchanged.</div>
        <?php endif; ?>

        <!-- BOTTOM: Closing Stock (matching Opening Stock columns & header) + Consumables + Conditional Pending -->
        <div class="table-responsive border-top">
            <table class="table table-sm table-bordered text-center align-middle mb-0 small" data-no-sort="1">
                <thead class="table-light">
                    <tr>
                        <th class="text-start" style="width:155px;">Stock</th>
                        <?php foreach (get_blood_groups() as $bg): ?><th class="text-danger"><?= e(format_blood_group($bg)) ?></th><?php endforeach; ?>
                        <th class="text-info-emphasis">FFP</th>
                        <th>Total</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="table-success fw-bold">
                        <td class="text-start">Closing Stock</td>
                        <?php foreach (get_blood_groups() as $bg): ?><td><?= (int)($bClose['groups'][$bg] ?? 0) ?></td><?php endforeach; ?>
                        <td><?= (int)($bClose['ffp'] ?? 0) ?></td>
                        <td><?= (int)($bClose['total_ready'] ?? 0) ?></td>
                    </tr>
                    <?php if (!empty($consumableItems)): ?>
                    <tr style="font-size:0.78rem;">
                        <td colspan="<?= count(get_blood_groups()) + 3 ?>" class="text-start py-1 px-2 bg-light-subtle">
                            <strong class="me-2 text-success-emphasis"><i class="bi bi-box2-heart me-1"></i>Closing Consumables:</strong>
                            <?php foreach ($consumableItems as $ci):
                                $cid = (int)$ci['id'];
                                $cVal = (int)($blk['cons_close'][$cid] ?? 0);
                            ?>
                            <span class="badge bg-white text-dark border me-1 mb-1 fw-normal">
                                <?= e(str_replace(' Kit', '', $ci['item_name'])) ?>: <strong><?= $cVal ?></strong>
                            </span>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php if (!empty($bPendBatches)): ?>
                    <tr class="table-warning" style="font-size:0.86rem;">
                        <td colspan="<?= count(get_blood_groups()) + 3 ?>" class="text-start py-1 px-3">
                            <strong class="me-2"><i class="bi bi-layers me-1"></i>Pending / Side Stock:</strong>
                            <?php foreach ($bPendBatches as $pb):
                                $gParts = [];
                                foreach ($pb['groups'] as $gLbl => $gCnt) {
                                    $gParts[] = $gCnt . ' ' . $gLbl;
                                }
                            ?>
                            <a href="<?= e(url('pages/pending_stock.php?supplier=' . urlencode($pb['supplier']))) ?>" class="badge bg-white text-dark border border-warning border-2 me-2 px-2 py-1 fw-semibold text-decoration-none" style="font-size:0.82rem;" title="Open Pending Stock Batches for <?= e($pb['supplier']) ?>">
                                <strong><?= e($pb['supplier']) ?> (<?= (int)$pb['total'] ?>):</strong> <?= e(implode(', ', $gParts)) ?> <i class="bi bi-box-arrow-up-right ms-1 small text-muted"></i>
                            </a>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="px-2 py-1 bg-light border-top d-flex flex-wrap justify-content-between align-items-center gap-2 small">
            <span><strong>Block Summary:</strong> Ready Close <strong><?= (int)($bClose['total_ready'] ?? 0) ?></strong></span>
            <span>
                Billed: <strong><?= format_money($bTot['sales_billed']) ?></strong> &bull;
                Due: <strong class="text-primary"><?= format_money($bTot['receivable_due']) ?></strong> &bull;
                <?php if ((float)($bTot['due_received'] ?? 0) > 0): ?>
                Due Received: <strong class="text-success">+<?= format_money($bTot['due_received']) ?></strong> &bull;
                <?php endif; ?>
                Online/Bank: <strong class="text-info-emphasis"><?= format_money($bNetBank) ?></strong> &bull;
                Cash Out: <strong class="text-danger"><?= format_money((float)$bTot['cash_out'] + (float)$bTot['cash_refund']) ?></strong> &bull;
                <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1">Cash In: <strong><?= format_money($bTot['cash_in']) ?></strong></span>
            </span>
        </div>
    </div>
    <?php endforeach; ?>

    <?php if (empty($autoBlocks)): ?>
    <div class="bbms-card p-4 text-center text-muted mb-3">No register blocks found for the selected date range (check From/To dates or uncheck "Hide empty blocks").</div>
    <?php else: ?>
    <div class="bbms-card border-success mb-2" id="ssAutoGrandSummary">
        <div class="bbms-card-header py-1 px-2 small fw-bold bg-success-subtle text-dark">
            <i class="bi bi-calculator me-1"></i>Range Grand Summary (<?= e(format_date($viewDate)) ?><?= $dateTo !== $viewDate ? ' &rarr; ' . e(format_date($dateTo)) : '' ?> &bull; <?= count($autoBlocks) ?> Blocks)
        </div>
        <div class="p-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2 small">
            <span>
                Opening Ready: <strong><?= (int)($openSnap['total_ready'] ?? 0) ?></strong> &bull;
                Total In (+): <strong class="text-primary">+<?= (int)$blockGrand['in'] ?></strong> &bull;
                Total Out (-): <strong class="text-danger">-<?= (int)$blockGrand['out'] ?></strong> &bull;
                Discard (-): <strong>-<?= (int)$blockGrand['discard'] ?></strong>
                <?= $blockGrand['pending'] > 0 ? ' &bull; Side/Pending: <strong class="text-warning-emphasis">' . (int)$blockGrand['pending'] . '</strong>' : '' ?>
                &bull; Closing Ready: <strong class="text-success"><?= (int)($closeSnap['total_ready'] ?? 0) ?></strong>
            </span>
            <span>
                Billed: <strong><?= format_money($blockGrand['billed']) ?></strong> &bull;
                <?php if ((float)$blockGrand['due_received'] > 0): ?>
                Due Received: <strong class="text-success">+<?= format_money($blockGrand['due_received']) ?></strong> &bull;
                <?php endif; ?>
                Cash In: <strong class="text-success"><?= format_money($blockGrand['cash_in']) ?></strong> &bull;
                Online/Bank: <strong class="text-info-emphasis"><?= format_money($blockGrand['bank_in']) ?></strong> &bull;
                Cash Out: <strong class="text-danger"><?= format_money($blockGrand['cash_out']) ?></strong> &bull;
                Due: <strong class="text-primary"><?= format_money($blockGrand['due']) ?></strong>
            </span>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php else: ?>
<!-- Top Strip: Opening Ready Stock + Opening Consumable Items (Register Notebook Header) -->
<?php
$sPendBatches = ((int)($totals['bags_in_pending_window'] ?? 0) > 0)
    ? bbms_group_pending_by_supplier($summary['pending_in_rows'] ?? [])
    : [];
?>
<div id="ssOpeningStrip" class="mb-2">
    <div class="bbms-card mb-1">
        <div class="bbms-card-header py-1 px-2 small fw-bold bg-light d-flex justify-content-between align-items-center">
            <span><i class="bi bi-box-arrow-in-right text-primary me-1"></i>Opening Stock (اوپننگ ریڈی اسٹاک)</span>
            <span class="badge bg-dark">Total Open: <?= (int)($openSnap['total_ready'] ?? 0) ?></span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-bordered text-center align-middle mb-0 small" data-no-sort="1">
                <tbody>
                    <tr class="fw-bold bg-light">
                        <?php foreach (get_blood_groups() as $bg): ?>
                        <td><div class="text-danger" style="font-size:0.7rem;"><?= e(format_blood_group($bg)) ?></div><div class="fs-6"><?= (int)($openSnap['groups'][$bg] ?? 0) ?></div></td>
                        <?php endforeach; ?>
                        <td><div class="text-info-emphasis" style="font-size:0.7rem;">FFP</div><div class="fs-6"><?= (int)($openSnap['ffp'] ?? 0) ?></div></td>
                        <td class="table-secondary"><div style="font-size:0.7rem;">TOTAL</div><div class="fs-6"><?= (int)($openSnap['total_ready'] ?? 0) ?></div></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <?php if (!empty($sPendBatches)): ?>
        <div class="px-2 py-1 bg-warning-subtle border-top small">
            <strong class="me-2"><i class="bi bi-layers me-1"></i>Pending / Side Stock (Not in Ready):</strong>
            <?php foreach ($sPendBatches as $pb):
                $gParts = [];
                foreach ($pb['groups'] as $gLbl => $gCnt) {
                    $gParts[] = $gCnt . ' ' . $gLbl;
                }
            ?>
            <a href="<?= e(url('pages/pending_stock.php?supplier=' . urlencode($pb['supplier']))) ?>" class="badge bg-white text-dark border border-warning border-2 me-2 mb-1 px-2 py-1 fw-semibold text-decoration-none" style="font-size:0.82rem;" title="Open Pending Stock Batches for <?= e($pb['supplier']) ?>">
                <strong><?= e($pb['supplier']) ?> (<?= (int)$pb['total'] ?>):</strong> <?= e(implode(', ', $gParts)) ?> <i class="bi bi-box-arrow-up-right ms-1 small text-muted"></i>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php if (!empty($consumableItems)): ?>
    <div class="bbms-card">
        <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
            <span><i class="bi bi-box2-heart text-primary me-1"></i>Consumable Items (Open)</span>
        </div>
        <div class="d-flex flex-wrap text-center border-top">
            <?php foreach ($consumableItems as $ci):
                $cid = (int)$ci['id'];
                $cmOpen = $consShiftMov[$cid] ?? ['open' => (int)$ci['quantity']];
                $cLbl = trim(str_ireplace(' Kit', '', (string)$ci['item_name']));
            ?>
            <div class="px-2 py-1 border-end border-bottom" style="flex:1 1 68px;">
                <div class="text-muted text-truncate" style="font-size:0.68rem;" title="<?= e($ci['item_name']) ?>"><?= e($cLbl) ?></div>
                <div class="fw-bold small"><?= (int)($cmOpen['open'] ?? 0) ?></div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Section 1: Chronological Register Entries (Everything in Order) -->
<div class="bbms-card mb-2" id="ssSectionLog">
    <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
        <span><i class="bi bi-list-ol text-primary me-1"></i>Chronological Shift Activity Sheet (ترتیب وائز مکمل انٹریز — <?= count($chronologicalRows) ?> Entries)</span>
        <span class="badge bg-dark"><?= count($chronologicalRows) ?> Row(s)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered table-hover align-middle mb-0 small" id="ssLogTable">
            <thead class="table-light">
                <tr>
                    <th style="width:32px;">#</th>
                    <th>Time</th>
                    <th>Type</th>
                    <th>Patient / Party / Source</th>
                    <th>Group / Donor / Bag No</th>
                    <th>Consumables Used</th>
                    <th class="text-end">Billed / Amt</th>
                    <th class="text-end text-success">Paid / In</th>
                    <th class="text-end text-primary">Due</th>
                    <th>Staff</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($chronologicalRows as $idx => $row):
                    $rowGroupDisp = (string)($row['group_display'] ?? $row['bag_detail'] ?? '—');
                    $rowBagDisp = (string)($row['bag_display'] ?? '');
                    $rowDonorDisp = (string)($row['donor'] ?? '');
                ?>
                <tr>
                    <td class="text-muted"><?= $idx + 1 ?></td>
                    <td class="text-nowrap"><?= e(date('h:i A', strtotime($row['sort_dt']))) ?></td>
                    <td><span class="badge <?= e($row['badge_cls']) ?>"><?= e($row['type_label']) ?></span></td>
                    <td>
                        <?php
                        $ptRaw2 = trim((string)($row['party'] ?? ''));
                        $ptSkip2 = ($ptRaw2 === '' || $ptRaw2 === '—' || stripos($ptRaw2, 'Returned / Cancelled') !== false || stripos($ptRaw2, 'Discard') !== false || stripos($ptRaw2, 'Lab Expense') !== false);
                        $ptUrl2 = url('pages/party_ledger.php?mode=party&party=' . urlencode($ptRaw2));
                        ?>
                        <?php if (!$ptSkip2): ?>
                        <a href="<?= e($ptUrl2) ?>" target="_blank" rel="noopener" class="text-decoration-none text-reset"><strong><?= e($row['party']) ?></strong></a>
                        <?php else: ?>
                        <strong><?= e($row['party']) ?></strong>
                        <?php endif; ?>
                        <?= $row['party_sub'] !== '' ? '<div class="text-muted" style="font-size:0.72rem;">' . e($row['party_sub']) . '</div>' : '' ?>
                    </td>
                    <td>
                        <div class="fw-semibold"><?= e($rowGroupDisp) ?></div>
                        <?= ($rowDonorDisp !== '' && $rowDonorDisp !== '—') ? '<div class="text-muted" style="font-size:0.72rem;">Donor: ' . e($rowDonorDisp) . '</div>' : '' ?>
                        <?= $rowBagDisp !== '' ? '<div class="text-muted" style="font-size:0.72rem;">' . e($rowBagDisp) . '</div>' : '' ?>
                    </td>
                    <td><?= e($row['consumables']) ?></td>
                    <td class="text-end"><?= $row['amount_total'] > 0 ? format_money($row['amount_total']) : '—' ?></td>
                    <td class="text-end fw-semibold <?= $row['amount_paid'] < 0 ? 'text-danger' : 'text-success' ?>">
                        <?= $row['amount_paid'] != 0 ? format_money($row['amount_paid']) : '—' ?>
                        <div class="text-muted fw-normal" style="font-size:0.68rem;"><?= e($row['pay_mode']) ?></div>
                    </td>
                    <td class="text-end fw-bold <?= $row['amount_due'] > 0 ? 'text-primary' : 'text-muted' ?>"><?= $row['amount_due'] > 0 ? format_money($row['amount_due']) : '—' ?></td>
                    <td><?= e($row['staff']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($chronologicalRows)): ?>
                <tr><td colspan="10" class="text-center text-muted py-4">No activity recorded in this shift / date window.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Closing Stock + Closing Consumables Strip (Directly below Activity Entries) -->
<div id="ssClosingStockStrip" class="mb-2">
    <div class="bbms-card mb-1 border-success-subtle">
        <div class="bbms-card-header py-1 px-2 small fw-bold bg-success-subtle text-dark d-flex justify-content-between align-items-center">
            <span><i class="bi bi-check2-square text-success me-1"></i>Closing Ready Stock Balance (اختتامی ریڈی اسٹاک)</span>
            <span class="badge bg-success">Total Ready: <?= (int)($closeSnap['total_ready'] ?? 0) ?></span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-bordered text-center align-middle mb-0 small" data-no-sort="1">
                <tbody>
                    <tr class="fw-bold bg-light">
                        <?php foreach (get_blood_groups() as $bg): ?>
                        <td><div class="text-danger" style="font-size:0.7rem;"><?= e(format_blood_group($bg)) ?></div><div class="fs-6"><?= (int)($closeSnap['groups'][$bg] ?? 0) ?></div></td>
                        <?php endforeach; ?>
                        <td><div class="text-info-emphasis" style="font-size:0.7rem;">FFP</div><div class="fs-6"><?= (int)($closeSnap['ffp'] ?? 0) ?></div></td>
                        <td class="table-success"><div class="text-success-emphasis" style="font-size:0.7rem;">TOTAL</div><div class="fs-6"><?= (int)($closeSnap['total_ready'] ?? 0) ?></div></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
    <?php if (!empty($consumableItems)): ?>
    <div class="bbms-card border-success-subtle">
        <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
            <span><i class="bi bi-box2-heart text-success me-1"></i>Consumable Items (Close)</span>
        </div>
        <div class="d-flex flex-wrap text-center border-top">
            <?php foreach ($consumableItems as $ci):
                $cid = (int)$ci['id'];
                $cmClose = $consShiftMov[$cid] ?? ['close' => (int)$ci['quantity']];
                $cLbl = trim(str_ireplace(' Kit', '', (string)$ci['item_name']));
            ?>
            <div class="px-2 py-1 border-end border-bottom" style="flex:1 1 68px;">
                <div class="text-muted text-truncate" style="font-size:0.68rem;" title="<?= e($ci['item_name']) ?>"><?= e($cLbl) ?></div>
                <div class="fw-bold small"><?= (int)($cmClose['close'] ?? 0) ?></div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Stock Balance Chart (Left) & Consumables Chart (Right) Side-by-Side -->
<div class="row g-2 mb-2 bbms-no-print" id="ssSectionStock">
    <div class="col-md-7">
        <div class="bbms-card h-100 d-flex flex-column">
            <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
                <span><i class="bi bi-droplet-half text-danger me-1"></i>Stock Chart (Opening &rarr; In / Out / Discard &rarr; Closing Ready)</span>
                <span class="badge bg-dark">Open: <?= (int)($openSnap['total_ready'] ?? 0) ?><?= (int)($totals['bags_discarded'] ?? 0) > 0 ? (' &bull; Discard: ' . (int)$totals['bags_discarded']) : '' ?> &bull; Ready: <?= (int)($closeSnap['total_ready'] ?? 0) ?></span>
            </div>
            <div class="table-responsive">
                <table class="table table-bordered text-center align-middle mb-0" id="ssStockTable" data-no-sort="1" style="font-size:0.9rem;">
                    <thead class="table-light">
                        <tr>
                            <th class="py-2">Status</th>
                            <?php foreach (get_blood_groups() as $bg): ?><th class="text-danger py-2"><?= e(format_blood_group($bg)) ?></th><?php endforeach; ?>
                            <th class="text-info-emphasis py-2">FFP</th>
                            <th class="py-2">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td class="fw-semibold text-start py-2">Opening</td>
                            <?php foreach (get_blood_groups() as $bg): ?><td class="py-2"><?= (int)($openSnap['groups'][$bg] ?? 0) ?></td><?php endforeach; ?>
                            <td class="py-2"><?= (int)($openSnap['ffp'] ?? 0) ?></td>
                            <td class="fw-bold py-2"><?= (int)($openSnap['total_ready'] ?? 0) ?></td>
                        </tr>
                        <tr class="text-primary">
                            <td class="fw-semibold text-start py-2">In (+)</td>
                            <?php foreach (get_blood_groups() as $bg): $iv = (int)($summary['group_movement'][$bg]['in'] ?? 0); ?><td class="py-2"><?= $iv > 0 ? '+' . $iv : '0' ?></td><?php endforeach; ?>
                            <?php $ffpIn = (int)($summary['group_movement']['FFP']['in'] ?? 0); ?>
                            <td class="py-2"><?= $ffpIn > 0 ? '+' . $ffpIn : '0' ?></td>
                            <td class="fw-bold py-2"><?= (int)$totals['bags_in'] > 0 ? '+' . (int)$totals['bags_in'] : '0' ?></td>
                        </tr>
                        <tr class="text-danger">
                            <td class="fw-semibold text-start py-2">Out (-)</td>
                            <?php foreach (get_blood_groups() as $bg): $ov = (int)($summary['group_movement'][$bg]['out'] ?? 0); ?><td class="py-2"><?= $ov > 0 ? '-' . $ov : '0' ?></td><?php endforeach; ?>
                            <?php $ffpOut = (int)($summary['group_movement']['FFP']['out'] ?? 0); ?>
                            <td class="py-2"><?= $ffpOut > 0 ? '-' . $ffpOut : '0' ?></td>
                            <td class="fw-bold py-2"><?= (int)$totals['bags_out'] > 0 ? '-' . (int)$totals['bags_out'] : '0' ?></td>
                        </tr>
                        <?php if ((int)($totals['bags_discarded'] ?? 0) > 0): ?>
                        <tr class="text-secondary">
                            <td class="fw-semibold text-start py-2">Discard (-)</td>
                            <?php foreach (get_blood_groups() as $bg): $dv = (int)($summary['group_movement'][$bg]['discard'] ?? 0); ?><td class="py-2"><?= $dv > 0 ? '-' . $dv : '0' ?></td><?php endforeach; ?>
                            <?php $ffpDisc = (int)($summary['group_movement']['FFP']['discard'] ?? 0); ?>
                            <td class="py-2"><?= $ffpDisc > 0 ? '-' . $ffpDisc : '0' ?></td>
                            <td class="fw-bold py-2">-<?= (int)$totals['bags_discarded'] ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php
                        $adjMap = [];
                        $hasAdjRow = false;
                        $adjTotal = 0;
                        foreach (get_blood_groups() as $bg) {
                            $expectedBg = (int)($openSnap['groups'][$bg] ?? 0)
                                + (int)($summary['group_movement'][$bg]['in'] ?? 0)
                                - (int)($summary['group_movement'][$bg]['out'] ?? 0)
                                - (int)($summary['group_movement'][$bg]['discard'] ?? 0);
                            $diffBg = (int)($closeSnap['groups'][$bg] ?? 0) - $expectedBg;
                            $adjMap[$bg] = $diffBg;
                            $adjTotal += $diffBg;
                            if ($diffBg !== 0) $hasAdjRow = true;
                        }
                        $expectedFfp = (int)($openSnap['ffp'] ?? 0)
                            + (int)($summary['group_movement']['FFP']['in'] ?? 0)
                            - (int)($summary['group_movement']['FFP']['out'] ?? 0)
                            - (int)($summary['group_movement']['FFP']['discard'] ?? 0);
                        $adjFfp = (int)($closeSnap['ffp'] ?? 0) - $expectedFfp;
                        $adjTotal += $adjFfp;
                        if ($adjFfp !== 0) $hasAdjRow = true;
                        ?>
                        <?php if ($hasAdjRow): ?>
                        <tr class="text-warning-emphasis bg-warning-subtle bg-opacity-25">
                            <td class="fw-semibold text-start py-2">Expired / Adj</td>
                            <?php foreach (get_blood_groups() as $bg): $av = $adjMap[$bg]; ?><td class="py-2"><?= $av > 0 ? '+' . $av : ($av < 0 ? (string)$av : '0') ?></td><?php endforeach; ?>
                            <td class="py-2"><?= $adjFfp > 0 ? '+' . $adjFfp : ($adjFfp < 0 ? (string)$adjFfp : '0') ?></td>
                            <td class="fw-bold py-2"><?= $adjTotal > 0 ? '+' . $adjTotal : (string)$adjTotal ?></td>
                        </tr>
                        <?php endif; ?>
                        <tr class="table-success fw-bold">
                            <td class="text-start py-2">Ready / Close</td>
                            <?php foreach (get_blood_groups() as $bg): ?><td class="py-2"><?= (int)($closeSnap['groups'][$bg] ?? 0) ?></td><?php endforeach; ?>
                            <td class="py-2"><?= (int)($closeSnap['ffp'] ?? 0) ?></td>
                            <td class="py-2"><?= (int)($closeSnap['total_ready'] ?? 0) ?></td>
                        </tr>
                        <?php if ((int)($totals['bags_in_pending_window'] ?? 0) > 0):
                            $chartPendBatches = bbms_group_pending_by_supplier($summary['pending_in_rows'] ?? []);
                        ?>
                        <tr class="table-warning fst-italic" style="font-size:0.86rem;">
                            <td class="text-start fw-semibold py-2">Side / Pending</td>
                            <?php foreach (get_blood_groups() as $bg): $pv = (int)($summary['group_movement'][$bg]['pending'] ?? 0); ?><td class="py-2"><?= $pv > 0 ? $pv : '—' ?></td><?php endforeach; ?>
                            <?php $ffpPend = (int)($summary['group_movement']['FFP']['pending'] ?? 0); ?>
                            <td class="py-2"><?= $ffpPend > 0 ? $ffpPend : '—' ?></td>
                            <td class="fw-bold py-2"><?= (int)$totals['bags_in_pending_window'] ?></td>
                        </tr>
                        <?php if (!empty($chartPendBatches)): ?>
                        <tr class="table-warning" style="font-size:0.88rem;">
                            <td colspan="<?= count(get_blood_groups()) + 3 ?>" class="text-start py-2 px-3">
                                <strong class="me-2"><i class="bi bi-layers me-1"></i>Pending Batches (Supplier-wise):</strong>
                                <?php foreach ($chartPendBatches as $pb):
                                    $gParts = [];
                                    foreach ($pb['groups'] as $gLbl => $gCnt) {
                                        $gParts[] = $gCnt . ' ' . $gLbl;
                                    }
                                ?>
                                <a href="<?= e(url('pages/pending_stock.php?supplier=' . urlencode($pb['supplier']))) ?>" class="badge bg-white text-dark border border-warning border-2 me-2 mb-1 px-2 py-1 fw-semibold text-decoration-none" style="font-size:0.84rem;" title="Open Pending Stock Batches for <?= e($pb['supplier']) ?>">
                                    <strong><?= e($pb['supplier']) ?> (<?= (int)$pb['total'] ?>):</strong> <?= e(implode(', ', $gParts)) ?> <i class="bi bi-box-arrow-up-right ms-1 small text-muted"></i>
                                </a>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                        <?php endif; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ((int)($totals['bags_in_pending_window'] ?? 0) === 0): ?>
            <div class="px-3 py-2 bg-warning-subtle border-top small text-dark d-flex align-items-center gap-2 mt-auto">
                <i class="bi bi-layers text-warning-emphasis"></i>
                <span><strong>Pending / Side Stock:</strong> None in this window (all bags in Ready stock).</span>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-md-5">
        <div class="bbms-card h-100">
            <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
                <span><i class="bi bi-box2-heart text-primary me-1"></i>Consumable Chart (Opening &rarr; In / Used &rarr; Closing)</span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered align-middle mb-0 small" id="ssConsTable">
                    <thead class="table-light"><tr><th>Item</th><th class="text-center">Open</th><th class="text-center">In (+)</th><th class="text-center">Used (-)</th><th class="text-end">Ready</th></tr></thead>
                    <tbody>
                        <?php foreach ($consumableItems as $ci):
                            $cid = (int)$ci['id'];
                            $cm = $consShiftMov[$cid] ?? ['open' => (int)$ci['quantity'], 'in' => 0, 'used' => 0, 'close' => (int)$ci['quantity']];
                        ?>
                        <tr>
                            <td class="fw-semibold"><?= e($ci['item_name']) ?></td>
                            <td class="text-center fw-semibold"><?= (int)$cm['open'] ?></td>
                            <td class="text-center text-primary"><?= $cm['in'] > 0 ? '+' . $cm['in'] : '0' ?></td>
                            <td class="text-center text-danger"><?= $cm['used'] > 0 ? '-' . $cm['used'] : '0' ?></td>
                            <td class="text-end fw-bold"><?= (int)$cm['close'] ?> <?= e($ci['unit_label']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Section 3: Final Cash / Online (Bank) / Due Reconciliation -->
<div class="row g-2" id="ssSectionFinance">
    <div class="col-12">
        <div class="bbms-card h-100">
            <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
                <span><i class="bi bi-cash-stack text-success me-1"></i>3. Cash, Online (Bank) &amp; Due Reconciliation (کیش، بینک اور بقایا کا خلاصہ)</span>
            </div>
            <div class="p-2">
                <table class="table table-sm table-bordered mb-0 small" id="ssFinanceTable">
                    <tr>
                        <td class="text-muted">Opening Cash Float (اوپننگ کیش)</td>
                        <td class="text-end fw-semibold">+ <?= format_money($totals['opening_cash']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Total Sales / Billed Amount (کل بلنگ)</td>
                        <td class="text-end fw-bold"><?= format_money($totals['sales_billed']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">
                            Due Received (پچھلا بقایا وصول)
                            <?php if ((float)($totals['due_received'] ?? 0) > 0): ?>
                            <small class="d-block text-muted">(Cash: <?= format_money($totals['due_received_cash'] ?? 0) ?> &bull; Online/Bank: <?= format_money($totals['due_received_bank'] ?? 0) ?>)</small>
                            <?php endif; ?>
                        </td>
                        <td class="text-end fw-bold text-success">+ <?= format_money($totals['due_received'] ?? 0) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">
                            Cash Received (نقد وصولی)
                            <?php if ((float)($totals['due_received_cash'] ?? 0) > 0): ?>
                            <small class="d-block text-muted">(Current Sale: <?= format_money($totals['sale_cash_in'] ?? 0) ?> + Due Receive: <?= format_money($totals['due_received_cash'] ?? 0) ?>)</small>
                            <?php endif; ?>
                        </td>
                        <td class="text-end fw-bold text-success">+ <?= format_money($totals['cash_in']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Cash Expenses &amp; Cash Refunds (نقد خرچہ / واپسی)</td>
                        <td class="text-end text-danger">- <?= format_money((float)$totals['cash_out'] + (float)$totals['cash_refund']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Receivable Due (لینے ہیں)</td>
                        <td class="text-end fw-bold khata-rec"><?= format_money($totals['receivable_due']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Payable Due (دینے ہیں)</td>
                        <td class="text-end fw-bold khata-pay"><?= format_money($totals['payable_due']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">
                            Online / Bank In (آن لائن وصولی)
                            <?php if ((float)($totals['due_received_bank'] ?? 0) > 0): ?>
                            <small class="d-block text-muted">(Current Sale: <?= format_money($totals['sale_bank_in'] ?? 0) ?> + Due Receive: <?= format_money($totals['due_received_bank'] ?? 0) ?>)</small>
                            <?php endif; ?>
                        </td>
                        <td class="text-end fw-bold text-info-emphasis">+ <?= format_money($totals['bank_in']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Bank Out &amp; Bank Refunds (بینک خرچہ / واپسی)</td>
                        <td class="text-end text-danger">- <?= format_money((float)$totals['bank_out'] + (float)$totals['bank_refund']) ?></td>
                    </tr>
                    <tr class="table-info fw-bold">
                        <td>Net Online / Bank Balance (بینک بیلنس)</td>
                        <td class="text-end fs-6 text-info-emphasis"><?= format_money($netBankBalance) ?></td>
                    </tr>
                    <tr class="table-success fw-bold border-top border-2">
                        <td>Remaining Cash in Hand (بقایا نقد کیش)</td>
                        <td class="text-end fs-6 text-dark"><?= format_money($totals['net_cash_hand']) ?></td>
                    </tr>
                    <?php
                    $sheetOwnerRows = db_fetch_all(
                        "SELECT * FROM owner_cash_handovers WHERE handover_date = ? AND status = 'Deposited' ORDER BY id ASC",
                        [$viewDate],
                        's'
                    );
                    $sheetOwnerCashTotal = 0.0;
                    foreach ($sheetOwnerRows as $sor) {
                        if (strtolower((string)($sor['payment_mode'] ?? 'Cash')) === 'cash') {
                            $sheetOwnerCashTotal += (float)$sor['amount'];
                        }
                    }
                    $sheetBalanceAfterOwner = round((float)$totals['net_cash_hand'] - $sheetOwnerCashTotal, 2);
                    ?>
                    <?php if (!empty($sheetOwnerRows)): ?>
                    <tr>
                        <td class="text-muted">
                            Owner Received (وصول شدہ کیش)
                            <?php foreach ($sheetOwnerRows as $sor): ?>
                            <small class="d-block text-muted">
                                <code><?= e($sor['handover_code']) ?></code> &bull; <?= e($sor['payment_mode']) ?>: <?= format_money($sor['amount']) ?><?= !empty($sor['notes']) ? ' (' . e($sor['notes']) . ')' : '' ?>
                            </small>
                            <?php endforeach; ?>
                        </td>
                        <td class="text-end fw-bold text-primary">- <?= format_money($sheetOwnerCashTotal) ?></td>
                    </tr>
                    <tr class="table-warning fw-bold">
                        <td>Balance After Owner Received (باقی فرق)</td>
                        <td class="text-end fs-6 text-dark"><?= format_money($sheetBalanceAfterOwner) ?></td>
                    </tr>
                    <?php endif; ?>
                </table>
                <?php if (has_any_perm(['finance.create', 'reports.view'])): ?>
                <div class="mt-2 pt-2 border-top bbms-no-print">
                    <div class="small fw-bold text-primary mb-1">
                        <i class="bi bi-person-check-fill me-1"></i>Owner Cash / Bank Receiving (اونر / مالک کی وصولی درج کریں)
                    </div>
                    <form method="post" class="row g-1 align-items-end">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="record_owner_cash_sheet">
                        <input type="hidden" name="ret_date" value="<?= e(date('d/m/Y', strtotime($viewDate))) ?>">
                        <input type="hidden" name="ret_filter" value="<?= e($shiftFilter) ?>">
                        <div class="col-4 col-sm-3">
                            <label class="form-label mb-0 text-muted" style="font-size:0.7rem;">Receiving Amt</label>
                            <input type="number" step="0.01" min="0.01" name="amount" class="form-control form-control-sm" placeholder="e.g. 11000" required>
                        </div>
                        <div class="col-4 col-sm-3">
                            <label class="form-label mb-0 text-muted" style="font-size:0.7rem;">Date</label>
                            <input type="text" name="handover_date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y', strtotime($viewDate))) ?>" required>
                        </div>
                        <div class="col-4 col-sm-2">
                            <label class="form-label mb-0 text-muted" style="font-size:0.7rem;">Mode</label>
                            <select name="payment_method" class="form-select form-select-sm" data-no-search="1">
                                <option value="Cash">Cash</option>
                                <option value="Bank Transfer">Bank Transfer</option>
                                <option value="Online">Online</option>
                            </select>
                        </div>
                        <div class="col-8 col-sm-2">
                            <label class="form-label mb-0 text-muted" style="font-size:0.7rem;">Note</label>
                            <input type="text" name="notes" class="form-control form-control-sm" placeholder="Optional">
                        </div>
                        <div class="col-4 col-sm-2 d-grid">
                            <button type="submit" class="btn btn-sm btn-primary fw-semibold">Save</button>
                        </div>
                    </form>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php if (false && has_perm('laboratory.view')): ?>
    <div class="col-md-5">
        <div class="bbms-card h-100 d-flex flex-column">
            <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
                <span><i class="bi bi-clipboard2-pulse text-primary me-1"></i>Lab Register Summary (لیب شیٹ)</span>
            </div>
            <div class="p-2 flex-grow-1 d-flex">
                <table class="table table-bordered align-middle mb-0 w-100 h-100" style="font-size:0.9rem;">
                    <tr>
                        <td class="text-muted py-2">Lab Tests / Slips (لیب ٹیسٹ)</td>
                        <td class="text-end fw-bold py-2"><?= (int)($lt['entry_count'] ?? 0) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted py-2">Lab Cash In (نقد وصولی)</td>
                        <td class="text-end text-success fw-bold py-2">+ <?= format_money($lt['cash_received'] ?? 0) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted py-2">Lab Online In (آن لائن وصولی)</td>
                        <td class="text-end text-info-emphasis fw-bold py-2">+ <?= format_money($lt['online_received'] ?? 0) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted py-2">Lab Receivable Due (لینے ہیں)</td>
                        <td class="text-end text-primary fw-bold py-2"><?= format_money($lt['total_lenay_hain'] ?? 0) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted py-2">Lab Payable (Shares/Exp — دینے ہیں)</td>
                        <td class="text-end text-danger fw-bold py-2"><?= format_money($lt['total_denay_hain'] ?? 0) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted py-2">Paid Shares &amp; Exp (ادا شدہ)</td>
                        <td class="text-end text-danger py-2">- <?= format_money((float)($lt['expense_paid'] ?? 0) + (float)($lt['share_paid'] ?? 0) + (float)($lt['dr_share_paid'] ?? 0)) ?></td>
                    </tr>
                    <tr class="table-success fw-bold">
                        <td class="py-2">Lab Final Cash in Hand (لیب نقد کیش)</td>
                        <td class="text-end fs-6 text-dark py-2"><?= format_money($lt['final_amount'] ?? 0) ?></td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
    <div class="col-12">
        <div class="bbms-card border-dark-subtle" id="ssCombinedFinalCash">
            <div class="p-2 px-3 bg-light d-flex flex-wrap justify-content-between align-items-center gap-2 small">
                <div class="fw-bold text-dark">
                    <i class="bi bi-wallet2 text-success me-1"></i>Combined Final Cash (بلڈ بینک + لیب مجموعی کیش):
                    <span class="text-muted fw-normal ms-1">Blood Bank <?= format_money($totals['net_cash_hand']) ?> + Lab <?= format_money($lt['final_amount'] ?? 0) ?></span>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <span class="badge bg-success fs-6 px-3 py-1">Grand Cash in Hand: <?= format_money($combinedFinalCash) ?></span>
                    <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle px-2 py-1">Grand Online / Bank: <?= format_money($combinedNetBank) ?></span>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- Export / Share / Print Bar -->
<div class="mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2 bbms-no-print">
    <a href="<?= e(url('pages/daily_report.php')) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-arrow-left-circle me-1"></i>Daily Control</a>
    <div class="d-flex gap-2 flex-wrap">
        <?php
        $ssExportSel = $isAutoBlockMode ? '#ssPrintHeader, #ssAutoBlocksContainer, #ssPrintSigs' : '#ssPrintHeader, #ssOpeningStrip, #ssSectionLog, #ssClosingStockStrip, #ssSectionFinance, #ssPrintSigs';
        ?>
        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" id="btnDownloadShiftSheet"
                data-doc-download="1"
                data-doc-selector="<?= e($ssExportSel) ?>"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Shift_Sheet_' . $sheetFileSafe . '.pdf') ?>"
                data-doc-title="<?= e('Shift Register Sheet - ' . format_date($viewDate)) ?>">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </button>
        <a href="<?= e($waHref) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success fw-semibold"
                data-doc-whatsapp="1"
                data-wa-url="<?= e($waHref) ?>"
                data-doc-selector="<?= e($ssExportSel) ?>"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Shift_Sheet_' . $sheetFileSafe . '.pdf') ?>"
                data-share-title="<?= e('Shift Register Sheet - ' . format_date($viewDate)) ?>"
                data-share-text="<?= e($waMsg) ?>">
            <i class="bi bi-whatsapp me-1"></i>WhatsApp PDF
        </a>
        <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold"
                data-doc-share="1"
                data-doc-selector="<?= e($ssExportSel) ?>"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Shift_Sheet_' . $sheetFileSafe . '.pdf') ?>"
                data-share-title="<?= e('Shift Register Sheet - ' . format_date($viewDate)) ?>"
                data-share-text="<?= e($waMsg) ?>">
            <i class="bi bi-share me-1"></i>Share PDF
        </button>
        <button type="button" onclick="window.print()" class="btn btn-sm btn-dark fw-semibold">
            <i class="bi bi-printer me-1"></i>Print Register Sheet
        </button>
    </div>
</div>

<div class="d-none d-print-flex justify-content-between mt-3 pt-2 small" id="ssPrintSigs">
    <div class="text-center" style="width:220px;border-top:1px solid #333;padding-top:4px;">Prepared / Handed Over By</div>
    <div class="text-center" style="width:220px;border-top:1px solid #333;padding-top:4px;">Verified By</div>
</div>

<?php
$ssOpenShift = bbms_get_open_shift();
$ssViewingOpenShift = $ssOpenShift && (
    $explicitShiftId === (int)$ssOpenShift['id']
    || ($explicitShiftId === 0 && ($viewDate === $todayStr || $viewDate === (string)($ssOpenShift['shift_date'] ?? $todayStr)))
);
if ($ssViewingOpenShift):
    $ssStaffUsers = db_fetch_all("SELECT id, username, full_name FROM users WHERE is_deleted = 0 AND status = 'active' ORDER BY full_name ASC");
    $ssCurUid = (int)current_user()['id'];
    $ssHandoverChoices = array_values(array_filter($ssStaffUsers, fn($su) => (int)$su['id'] !== $ssCurUid)) ?: $ssStaffUsers;
?>
<div class="border border-dark border-2 rounded p-3 bg-secondary-subtle mt-3 bbms-no-print" id="ssLockShiftBox">
    <div class="small fw-bold text-dark mb-2">
        <i class="bi bi-lock-fill text-danger me-1"></i>Lock Active Shift (<?= e($ssOpenShift['shift_code']) ?> &mdash; <?= e($ssOpenShift['staff_name']) ?> &mdash; <?= e(format_date((string)($ssOpenShift['shift_date'] ?? date('Y-m-d')))) ?>)
    </div>
    <form method="post" class="row g-2 align-items-end" onsubmit="return confirm('Lock & close this shift and sign out?');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="close_shift">
        <input type="hidden" name="shift_id" value="<?= (int)$ssOpenShift['id'] ?>">
        <div class="col-12 col-md-4">
            <input type="text" name="handover_to" list="ssHandoverList" class="form-control form-control-sm" placeholder="Handover to (Optional)">
            <datalist id="ssHandoverList">
                <?php foreach ($ssHandoverChoices as $su): ?>
                <option value="<?= e($su['full_name']) ?>"></option>
                <?php endforeach; ?>
                <option value="Doctor Sahib (Owner)"></option>
            </datalist>
        </div>
        <div class="col-12 col-md-5">
            <input type="text" name="handover_notes" class="form-control form-control-sm" placeholder="Optional note...">
        </div>
        <div class="col-12 col-md-3">
            <button type="submit" class="btn btn-sm btn-dark w-100 fw-semibold"><i class="bi bi-lock-fill me-1"></i>Lock Shift (شفٹ لاک کریں)</button>
        </div>
    </form>
</div>
<?php elseif ($viewDate === $todayStr && $explicitShiftId === 0): ?>
<div class="alert alert-light border mt-3 mb-0 small text-muted bbms-no-print">
    <i class="bi bi-lock me-1"></i>No active open shift right now (Already locked/closed, or start a shift from <a href="<?= e(url('pages/daily_report.php')) ?>">Daily Control</a>).
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
