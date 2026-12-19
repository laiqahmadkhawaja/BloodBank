<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_any_perm(['reports.view', 'inventory.view', 'issues.view']);

bbms_simple_defaults_ensure();
bbms_daily_report_ensure();
bbms_consumables_ensure();
bbms_ensure_issue_donor_overrides_table();

$todayStr = date('Y-m-d');
$viewDate = bbms_parse_date((string)($_GET['date'] ?? ''), $todayStr) ?: $todayStr;
$rawShiftFilter = (string)($_GET['shift_filter'] ?? 'full_day');
$shiftFilter = in_array($rawShiftFilter, ['full_day', 'morning', 'night'], true) ? $rawShiftFilter : 'full_day';
$explicitShiftId = (int)($_GET['shift_id'] ?? 0);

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
$chronologicalRows = bbms_build_shift_chronological_log($summary);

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
$centerTitle = bbms_center_title();
$sheetFileSafe = preg_replace('/[^A-Za-z0-9_-]+/', '_', $viewDate . '_' . $shiftFilter);

$waLines = [
    '*' . $centerTitle . '*',
    'SHIFT / FULL-DAY REGISTER (' . format_date($viewDate) . ')',
    $resolved['label'],
    'Staff On Duty: ' . $resolved['staff_summary'],
    'Stock: Open ' . (int)($openSnap['total_ready'] ?? 0) . ' | In +' . (int)$totals['bags_in'] . ' | Out -' . (int)$totals['bags_out'] . ' | Ready ' . (int)($closeSnap['total_ready'] ?? 0),
    'Billed: ' . format_money($totals['sales_billed']) . ' | Due: ' . format_money($totals['receivable_due']) . ' | Online/Bank: ' . format_money($totals['bank_in']),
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
@page { size: A4 landscape; margin: 5mm 6mm; }
#ssPrintHeader, #ssSectionStock, #ssSectionLog, #ssSectionFinance, #ssPrintSigs {
    color: #000 !important;
}
#ssPrintHeader *, #ssSectionStock *, #ssSectionLog *, #ssSectionFinance *, #ssPrintSigs * {
    color: #000 !important;
}
#ssPrintHeader .badge.bg-dark,
#ssSectionStock .badge.bg-dark,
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
.bbms-pdf-landscape #ssSectionStock .bbms-card,
.bbms-pdf-landscape #ssSectionLog,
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
    #ssSectionStock { display: grid !important; grid-template-columns: 1.32fr 1fr !important; gap: 6px !important; margin: 0 0 4px 0 !important; break-inside: avoid; page-break-inside: avoid; }
    #ssSectionStock > [class*="col-"] { width: 100% !important; max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
    #ssSectionFinance { display: grid !important; grid-template-columns: 1.15fr 1fr !important; gap: 6px !important; margin: 0 !important; break-inside: avoid; page-break-inside: avoid; }
    #ssSectionFinance > .col-md-7,
    #ssSectionFinance > .col-md-5 { width: 100% !important; max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
    #ssSectionFinance > .col-12 { grid-column: 1 / -1 !important; width: 100% !important; max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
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

<!-- Search by Date & Shift Bar -->
<div class="bbms-card p-3 mb-3 bbms-no-print">
    <form method="get" class="row g-2 align-items-end">
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Date (DD/MM/YYYY)</label>
            <input type="text" name="date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y', strtotime($viewDate))) ?>" required>
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small fw-semibold mb-1">Search By Shift</label>
            <select name="shift_filter" class="form-select form-select-sm" data-no-search="1" onchange="this.form.submit()">
                <option value="full_day" <?= $shiftFilter === 'full_day' ? 'selected' : '' ?>>Full Day (Morning + Night Shifts)</option>
                <option value="morning" <?= $shiftFilter === 'morning' ? 'selected' : '' ?>>Morning Shift (08:00 AM - 08:00 PM)</option>
                <option value="night" <?= $shiftFilter === 'night' ? 'selected' : '' ?>>Night Shift (08:00 PM - 08:00 AM)</option>
            </select>
        </div>
        <div class="col-12 col-md-2 d-flex gap-1">
            <button type="submit" class="btn btn-sm btn-blood flex-fill fw-semibold"><i class="bi bi-search me-1"></i>Load Sheet</button>
        </div>
        <div class="col-12 col-md-5 text-md-end">
            <div class="small fw-semibold text-primary"><i class="bi bi-person-badge me-1"></i>Staff On Duty: <span class="text-dark"><?= e($resolved['staff_summary']) ?></span></div>
            <div class="text-muted" style="font-size:0.72rem;">Window: <?= e(format_datetime($sinceDt)) ?> &rarr; <?= $untilDt ? e(format_datetime($untilDt)) : 'Live Now' ?></div>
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

<!-- Section 1: Opening -> In -> Out -> Closing Blood Stock & Consumables Balance -->
<div class="row g-2 mb-2" id="ssSectionStock">
    <div class="col-12">
        <div class="bbms-card">
            <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
                <span><i class="bi bi-droplet-half text-danger me-1"></i>1. Blood Stock Balance (Opening &rarr; In / Out / Discard &rarr; Closing Ready)</span>
                <span class="badge bg-dark">Open: <?= (int)($openSnap['total_ready'] ?? 0) ?><?= (int)($totals['bags_discarded'] ?? 0) > 0 ? (' &bull; Discard: ' . (int)$totals['bags_discarded']) : '' ?> &bull; Ready: <?= (int)($closeSnap['total_ready'] ?? 0) ?></span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered text-center align-middle mb-0 small" id="ssStockTable" data-no-sort="1">
                    <thead class="table-light">
                        <tr>
                            <th>Status</th>
                            <?php foreach (get_blood_groups() as $bg): ?><th class="text-danger"><?= e(format_blood_group($bg)) ?></th><?php endforeach; ?>
                            <th class="text-info-emphasis">FFP</th>
                            <th>Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td class="fw-semibold text-start">Opening</td>
                            <?php foreach (get_blood_groups() as $bg): ?><td><?= (int)($openSnap['groups'][$bg] ?? 0) ?></td><?php endforeach; ?>
                            <td><?= (int)($openSnap['ffp'] ?? 0) ?></td>
                            <td class="fw-bold"><?= (int)($openSnap['total_ready'] ?? 0) ?></td>
                        </tr>
                        <tr class="text-primary">
                            <td class="fw-semibold text-start">In (+)</td>
                            <?php foreach (get_blood_groups() as $bg): $iv = (int)($summary['group_movement'][$bg]['in'] ?? 0); ?><td><?= $iv > 0 ? '+' . $iv : '0' ?></td><?php endforeach; ?>
                            <?php $ffpIn = (int)($summary['group_movement']['FFP']['in'] ?? 0); ?>
                            <td><?= $ffpIn > 0 ? '+' . $ffpIn : '0' ?></td>
                            <td class="fw-bold"><?= (int)$totals['bags_in'] > 0 ? '+' . (int)$totals['bags_in'] : '0' ?></td>
                        </tr>
                        <tr class="text-danger">
                            <td class="fw-semibold text-start">Out (-)</td>
                            <?php foreach (get_blood_groups() as $bg): $ov = (int)($summary['group_movement'][$bg]['out'] ?? 0); ?><td><?= $ov > 0 ? '-' . $ov : '0' ?></td><?php endforeach; ?>
                            <?php $ffpOut = (int)($summary['group_movement']['FFP']['out'] ?? 0); ?>
                            <td><?= $ffpOut > 0 ? '-' . $ffpOut : '0' ?></td>
                            <td class="fw-bold"><?= (int)$totals['bags_out'] > 0 ? '-' . (int)$totals['bags_out'] : '0' ?></td>
                        </tr>
                        <tr class="text-secondary">
                            <td class="fw-semibold text-start">Discard (-)</td>
                            <?php foreach (get_blood_groups() as $bg): $dv = (int)($summary['group_movement'][$bg]['discard'] ?? 0); ?><td><?= $dv > 0 ? '-' . $dv : '0' ?></td><?php endforeach; ?>
                            <?php $ffpDisc = (int)($summary['group_movement']['FFP']['discard'] ?? 0); ?>
                            <td><?= $ffpDisc > 0 ? '-' . $ffpDisc : '0' ?></td>
                            <td class="fw-bold"><?= (int)($totals['bags_discarded'] ?? 0) > 0 ? '-' . (int)$totals['bags_discarded'] : '0' ?></td>
                        </tr>
                        <tr class="table-success fw-bold">
                            <td class="text-start">Ready / Close</td>
                            <?php foreach (get_blood_groups() as $bg): ?><td><?= (int)($closeSnap['groups'][$bg] ?? 0) ?></td><?php endforeach; ?>
                            <td><?= (int)($closeSnap['ffp'] ?? 0) ?></td>
                            <td><?= (int)($closeSnap['total_ready'] ?? 0) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-12">
        <div class="bbms-card">
            <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
                <span><i class="bi bi-box2-heart text-primary me-1"></i>Consumables Stock (Opening &rarr; In / Used &rarr; Ready Balance)</span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered align-middle mb-0 small" id="ssConsTable">
                    <thead class="table-light"><tr><th>Item</th><th class="text-center">Opening</th><th class="text-center">In (+)</th><th class="text-center">Used (-)</th><th class="text-end">Ready Balance</th></tr></thead>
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

<!-- Section 2: Chronological Register Entries (Everything in Order) -->
<div class="bbms-card mb-2" id="ssSectionLog">
    <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
        <span><i class="bi bi-list-ol text-primary me-1"></i>2. Chronological Shift Activity Sheet (ترتیب وائز مکمل انٹریز — <?= count($chronologicalRows) ?> Entries)</span>
        <span class="badge bg-dark"><?= count($chronologicalRows) ?> Row(s)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered table-hover align-middle mb-0 small" id="ssLogTable">
            <thead class="table-light">
                <tr>
                    <th style="width:32px;">#</th>
                    <th>Time</th>
                    <th>Type</th>
                    <th>Ref / Voucher</th>
                    <th>Patient / Party / Source</th>
                    <th>Bag / Group / Donor</th>
                    <th>Consumables Used</th>
                    <th class="text-end">Billed / Amt</th>
                    <th class="text-end text-success">Paid / In</th>
                    <th class="text-end text-primary">Due</th>
                    <th>Staff</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($chronologicalRows as $idx => $row): ?>
                <tr>
                    <td class="text-muted"><?= $idx + 1 ?></td>
                    <td class="text-nowrap"><?= e(date('h:i A', strtotime($row['sort_dt']))) ?></td>
                    <td><span class="badge <?= e($row['badge_cls']) ?>"><?= e($row['type_label']) ?></span></td>
                    <td>
                        <code><?= e($row['ref']) ?></code>
                        <?= $row['sub_ref'] !== '' ? '<div class="text-muted" style="font-size:0.7rem;">' . e($row['sub_ref']) . '</div>' : '' ?>
                    </td>
                    <td>
                        <strong><?= e($row['party']) ?></strong>
                        <?= $row['party_sub'] !== '' ? '<div class="text-muted" style="font-size:0.72rem;">' . e($row['party_sub']) . '</div>' : '' ?>
                    </td>
                    <td>
                        <?= e($row['bag_detail']) ?>
                        <?= ($row['donor'] !== '' && $row['donor'] !== '—') ? '<div class="text-muted" style="font-size:0.72rem;">Donor: ' . e($row['donor']) . '</div>' : '' ?>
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
                <tr><td colspan="11" class="text-center text-muted py-4">No activity recorded in this shift / date window.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Section 3: Final Cash / Online (Bank) / Due Reconciliation -->
<div class="row g-2" id="ssSectionFinance">
    <div class="<?= has_perm('laboratory.view') ? 'col-md-7' : 'col-12' ?>">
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
                        <td class="text-muted">Cash Received (نقد وصولی)</td>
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
                        <td class="text-muted">Online / Bank In (آن لائن وصولی)</td>
                        <td class="text-end fw-bold text-info-emphasis">+ <?= format_money($totals['bank_in']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Bank Out &amp; Bank Refunds (بینک خرچہ / واپسی)</td>
                        <td class="text-end text-danger">- <?= format_money((float)$totals['bank_out'] + (float)$totals['bank_refund']) ?></td>
                    </tr>
                    <tr class="table-success fw-bold">
                        <td>Remaining Cash in Hand (بقایا نقد کیش)</td>
                        <td class="text-end fs-6 text-dark"><?= format_money($totals['net_cash_hand']) ?></td>
                    </tr>
                    <tr class="table-info fw-bold">
                        <td>Net Online / Bank Balance (بینک بیلنس)</td>
                        <td class="text-end fs-6 text-info-emphasis"><?= format_money($netBankBalance) ?></td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
    <?php if (has_perm('laboratory.view')): ?>
    <div class="col-md-5">
        <div class="bbms-card h-100">
            <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
                <span><i class="bi bi-clipboard2-pulse text-primary me-1"></i>Lab Register Summary (لیب شیٹ)</span>
            </div>
            <div class="p-2">
                <table class="table table-sm table-bordered mb-0 small">
                    <tr><td class="text-muted">Lab Tests / Slips</td><td class="text-end fw-bold"><?= (int)($lt['entry_count'] ?? 0) ?></td><td class="text-muted">Lab Receivable Due</td><td class="text-end text-primary fw-bold"><?= format_money($lt['total_lenay_hain'] ?? 0) ?></td></tr>
                    <tr><td class="text-muted">Lab Cash In</td><td class="text-end text-success fw-bold"><?= format_money($lt['cash_received'] ?? 0) ?></td><td class="text-muted">Lab Payable (Shares/Exp)</td><td class="text-end text-danger fw-bold"><?= format_money($lt['total_denay_hain'] ?? 0) ?></td></tr>
                    <tr><td class="text-muted">Lab Online In</td><td class="text-end text-info-emphasis fw-bold"><?= format_money($lt['online_received'] ?? 0) ?></td><td class="text-muted">Paid Shares &amp; Exp</td><td class="text-end text-danger">- <?= format_money((float)($lt['expense_paid'] ?? 0) + (float)($lt['share_paid'] ?? 0) + (float)($lt['dr_share_paid'] ?? 0)) ?></td></tr>
                    <tr class="table-light fw-bold"><td colspan="2">Lab Final Cash in Hand</td><td colspan="2" class="text-end text-dark"><?= format_money($lt['final_amount'] ?? 0) ?></td></tr>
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

<!-- Export / Share / Print Bar -->
<div class="mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2 bbms-no-print">
    <a href="<?= e(url('pages/daily_report.php')) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-arrow-left-circle me-1"></i>Daily Control</a>
    <div class="d-flex gap-2 flex-wrap">
        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" id="btnDownloadShiftSheet"
                data-doc-download="1"
                data-doc-selector="#ssPrintHeader, #ssSectionStock, #ssSectionLog, #ssSectionFinance, #ssPrintSigs"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Shift_Sheet_' . $sheetFileSafe . '.pdf') ?>"
                data-doc-title="<?= e('Shift Register Sheet - ' . format_date($viewDate)) ?>">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </button>
        <a href="<?= e($waHref) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success fw-semibold"
                data-doc-whatsapp="1"
                data-wa-url="<?= e($waHref) ?>"
                data-doc-selector="#ssPrintHeader, #ssSectionStock, #ssSectionLog, #ssSectionFinance, #ssPrintSigs"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Shift_Sheet_' . $sheetFileSafe . '.pdf') ?>"
                data-share-title="<?= e('Shift Register Sheet - ' . format_date($viewDate)) ?>"
                data-share-text="<?= e($waMsg) ?>">
            <i class="bi bi-whatsapp me-1"></i>WhatsApp PDF
        </a>
        <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold"
                data-doc-share="1"
                data-doc-selector="#ssPrintHeader, #ssSectionStock, #ssSectionLog, #ssSectionFinance, #ssPrintSigs"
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

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
