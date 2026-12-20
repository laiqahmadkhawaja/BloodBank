<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_any_perm(['reports.view', 'issues.view']);

$todayStr = date('Y-m-d');
$dateFromRaw = trim((string)($_GET['from'] ?? ''));
$dateToRaw = trim((string)($_GET['to'] ?? ''));
$dateFrom = $dateFromRaw !== '' ? (bbms_parse_date($dateFromRaw, '') ?: '') : '';
$dateTo = $dateToRaw !== '' ? (bbms_parse_date($dateToRaw, '') ?: '') : '';
$catFilter = trim((string)($_GET['category'] ?? ''));
$userFilter = trim((string)($_GET['user'] ?? ''));
$qFilter = trim((string)($_GET['q'] ?? ''));

$events = bbms_get_live_activity_feed([
    'from' => $dateFrom,
    'to' => $dateTo,
    'category' => $catFilter,
    'user' => $userFilter,
    'q' => $qFilter,
], 250);

$staffUsers = array_values(array_unique(array_filter(array_column(
    db_fetch_all("SELECT DISTINCT COALESCE(NULLIF(u.full_name, ''), NULLIF(al.username, '')) AS nm FROM audit_logs al LEFT JOIN users u ON u.id = al.user_id ORDER BY nm ASC"),
    'nm'
))));

$page_title = 'Live Operational Activity & History Log';
$page_subtitle = 'مکمل آپریشنل ہسٹری — Search Stock In, Stock Out, Returns, Edits, Deletes, Cash Receipts, Due Collections & Lab Events';
$breadcrumbs = [
    ['label' => 'Patient Issue & Report', 'url' => url('pages/quick_issue.php')],
    ['label' => 'Activity & History Log'],
];
$page_actions = '<div class="d-flex gap-2 bbms-no-print">'
    . '<a href="' . e(url('pages/quick_issue.php')) . '" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to Issue &amp; Report</a>'
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark"><i class="bi bi-printer me-1"></i>Print History</button>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>

<div class="bbms-card p-3 mb-3 bbms-no-print">
    <form method="get" class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">Search Keyword (تلاش)</label>
            <input type="text" name="q" class="form-control form-control-sm" value="<?= e($qFilter) ?>" placeholder="Bag #, patient, party, amount, slip...">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Activity Type</label>
            <select name="category" class="form-select form-select-sm" data-no-search="1">
                <option value="">All Activity</option>
                <option value="stock_in" <?= $catFilter === 'stock_in' ? 'selected' : '' ?>>Stock In (Purchase / Donate)</option>
                <option value="stock_out" <?= $catFilter === 'stock_out' ? 'selected' : '' ?>>Stock Out / Bleed / Sep</option>
                <option value="payments" <?= $catFilter === 'payments' ? 'selected' : '' ?>>Payments / Due / Expense</option>
                <option value="returns" <?= $catFilter === 'returns' ? 'selected' : '' ?>>Returns</option>
                <option value="edits_deletes" <?= $catFilter === 'edits_deletes' ? 'selected' : '' ?>>Edits / Deletes / Voids</option>
                <option value="lab_shift" <?= $catFilter === 'lab_shift' ? 'selected' : '' ?>>Lab &amp; Shifts</option>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Staff / User</label>
            <select name="user" class="form-select form-select-sm">
                <option value="">All Staff</option>
                <?php foreach ($staffUsers as $su): ?>
                <option value="<?= e($su) ?>" <?= $userFilter === $su ? 'selected' : '' ?>><?= e($su) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">From (DD/MM/YYYY)</label>
            <input type="text" name="from" data-pk-date="1" class="form-control form-control-sm" value="<?= e($dateFrom !== '' ? date('d/m/Y', strtotime($dateFrom)) : '') ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">To (DD/MM/YYYY)</label>
            <input type="text" name="to" data-pk-date="1" class="form-control form-control-sm" value="<?= e($dateTo !== '' ? date('d/m/Y', strtotime($dateTo)) : '') ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="col-12 col-md-1 d-flex gap-1">
            <button type="submit" class="btn btn-sm btn-blood w-100 fw-semibold">Filter</button>
        </div>
    </form>
</div>

<div class="bbms-card">
    <div class="bbms-card-header bg-light fw-bold">
        <span><i class="bi bi-activity text-danger me-2"></i>Operational Activity History (<?= count($events) ?> Events)</span>
        <a href="<?= e(url('pages/activity_history.php')) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2 bbms-no-print">Reset Filters</a>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small" id="ahTable" data-sortable="1">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Date / Time</th>
                    <th>Type</th>
                    <th>Action / Ref</th>
                    <th>Details (تفصیل)</th>
                    <th>Staff</th>
                    <th class="bbms-no-print" data-no-sort="1">Open</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($events as $idx => $ev): ?>
                <tr>
                    <td class="text-muted"><?= $idx + 1 ?></td>
                    <td class="text-nowrap" data-sort-val="<?= (int)strtotime($ev['created_at']) ?>"><?= e(format_datetime($ev['created_at'])) ?></td>
                    <td><span class="badge <?= e($ev['badge_cls']) ?>"><?= e($ev['badge_label']) ?></span></td>
                    <td>
                        <?php if (!empty($ev['party_name'])): ?>
                            <div class="fw-bold text-dark"><?= e($ev['party_name']) ?></div>
                            <?php if (!empty($ev['party_sub'])): ?><div class="text-muted" style="font-size:0.72rem;"><?= e($ev['party_sub']) ?></div><?php endif; ?>
                        <?php else: ?>
                            <strong><?= e($ev['action_title']) ?></strong>
                        <?php endif; ?>
                        <?php if ($ev['ref'] !== '—'): ?><div><code><?= e($ev['ref']) ?></code></div><?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($ev['unit_badges']) || !empty($ev['comp_badges']) || $ev['amount_total'] !== null): ?>
                        <div class="d-flex flex-wrap align-items-center gap-1">
                            <?php if ((int)($ev['qty'] ?? 0) > 0): ?><span class="badge bg-light text-dark border"><?= (int)$ev['qty'] ?> Unit</span><?php endif; ?>
                            <?php foreach ($ev['unit_badges'] ?? [] as $ub): ?><?= blood_group_badge($ub['bg']) ?><?php endforeach; ?>
                            <?php foreach ($ev['comp_badges'] ?? [] as $cb): ?><span class="badge <?= e($cb['cls']) ?> fw-bold"><?= e($cb['label']) ?></span><?php endforeach; ?>
                            <?php if ($ev['amount_total'] !== null): ?>
                                <strong class="ms-1"><?= format_money($ev['amount_total']) ?></strong>
                                <?php if ((float)($ev['amount_due'] ?? 0) > 0.009): ?>
                                    <span class="badge bg-warning text-dark">Due <?= number_format((float)$ev['amount_due'], 0) ?></span>
                                <?php elseif (!empty($ev['pay_label'])): ?>
                                    <span class="badge bg-success-subtle text-success border border-success-subtle"><?= e($ev['pay_label']) ?></span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <?php else: ?>
                            <?= e($ev['summary'] ?: '—') ?>
                        <?php endif; ?>
                    </td>
                    <td><?= e($ev['actor']) ?></td>
                    <td class="bbms-no-print">
                        <?php if ($ev['is_issue_link']): ?>
                        <div class="d-flex gap-1">
                            <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$ev['record_id'])) ?>" class="btn btn-sm btn-outline-dark py-0 px-2">Bill</a>
                            <a href="<?= e(url('pages/issue_report.php?id=' . (int)$ev['record_id'])) ?>" class="btn btn-sm btn-outline-danger py-0 px-2">Report</a>
                        </div>
                        <?php else: ?>
                        <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($events)): ?>
                <tr><td colspan="7" class="text-center text-muted py-4">No activity history matches these filters.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
