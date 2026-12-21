<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('inventory.view');

$canVerifyPending = has_any_perm(['inventory.create', 'inventory.approve', 'laboratory.approve']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!$canVerifyPending) {
        set_flash('danger', 'You do not have permission to approve or discard pending stock.');
        redirect('pages/pending_stock.php');
    }

    $postAction = $_POST['action'] ?? '';
    $uid = (int)current_user()['id'];

    if ($postAction === 'approve_pending_unit') {
        try {
            $cnt = bbms_approve_pending_purchase_units([(int)($_POST['unit_id'] ?? 0)], $uid);
            set_flash('success', "Approved {$cnt} Pending Stock bag into Available Stock.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/pending_stock.php');
    } elseif ($postAction === 'approve_pending_bulk') {
        try {
            $cnt = bbms_approve_pending_purchase_units($_POST['pending_unit_ids'] ?? [], $uid);
            set_flash('success', "Approved {$cnt} Pending Stock bag(s) into Available Stock.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/pending_stock.php');
    } elseif ($postAction === 'discard_pending_unit') {
        try {
            $cnt = bbms_discard_pending_purchase_units([(int)($_POST['unit_id'] ?? 0)], $uid);
            set_flash('warning', "Rejected / discarded {$cnt} Pending Stock bag.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/pending_stock.php');
    } elseif ($postAction === 'switch_pending_expense_payment') {
        try {
            $expId = (int)($_POST['expense_id'] ?? 0);
            $newMethod = trim((string)($_POST['new_method'] ?? 'Payment Due'));
            $res = bbms_update_supplier_expense_payment($expId, $newMethod, null, null, $uid);
            set_flash('success', "Updated Purchase Bill {$res['expense_code']} ({$res['vendor_name']}): Payment method switched to '{$res['payment_method']}' (" . format_money($res['amount']) . ").");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/pending_stock.php');
    }
}

$bloodGroups = get_blood_groups();
$bgFilter = trim((string)($_GET['blood_group'] ?? ''));
if ($bgFilter !== '' && !in_array($bgFilter, $bloodGroups, true) && $bgFilter !== 'FFP') {
    $bgFilter = '';
}
$fromInput = trim((string)($_GET['from'] ?? ''));
$toInput = trim((string)($_GET['to'] ?? ''));
$fromDate = $fromInput !== '' ? (bbms_parse_date($fromInput) ?? '') : '';
$toDate = $toInput !== '' ? (bbms_parse_date($toInput) ?? '') : '';
$qFilter = trim((string)($_GET['q'] ?? ''));
$supplierFilter = trim((string)($_GET['supplier'] ?? ''));
$outcomeFilter = trim((string)($_GET['outcome'] ?? ''));
if (!in_array($outcomeFilter, ['', 'pending', 'approved', 'rejected'], true)) {
    $outcomeFilter = '';
}
$hasSearchFilter = ($fromDate !== '' || $toDate !== '' || $qFilter !== '' || $supplierFilter !== '' || $outcomeFilter !== '');

$allPendingUnits = bbms_get_pending_stock_units();
$groupCounts = [];
foreach ($bloodGroups as $bgKey) {
    $groupCounts[$bgKey] = 0;
}
foreach ($allPendingUnits as $pu) {
    $g = (string)($pu['confirmed_blood_group'] ?: $pu['initial_blood_group']);
    $groupCounts[$g] = ($groupCounts[$g] ?? 0) + 1;
}
$groupCounts = array_filter($groupCounts, fn($cnt) => $cnt > 0);

$pendingUnits = array_values(array_filter($allPendingUnits, function ($u) use ($bgFilter, $fromDate, $toDate, $qFilter, $supplierFilter) {
    $uBg = (string)($u['confirmed_blood_group'] ?: $u['initial_blood_group']);
    if ($bgFilter !== '' && $uBg !== $bgFilter) {
        return false;
    }
    if ($supplierFilter !== '' && strcasecmp(trim((string)($u['supplier_name'] ?? '')), $supplierFilter) !== 0) {
        return false;
    }
    $uDate = substr((string)($u['created_at'] ?? $u['collection_datetime']), 0, 10);
    if ($fromDate !== '' && $uDate < $fromDate) {
        return false;
    }
    if ($toDate !== '' && $uDate > $toDate) {
        return false;
    }
    if ($qFilter !== '') {
        $needle = strtolower($qFilter);
        $hay = strtolower(($u['supplier_name'] ?? '') . ' ' . ($u['barcode'] ?? '') . ' ' . ($u['unit_code'] ?? '') . ' ' . ($u['notes'] ?? ''));
        if (strpos($hay, $needle) === false) {
            return false;
        }
    }
    return true;
}));

$historyFrom = ($fromDate !== '' || $toDate !== '' || $qFilter !== '' || $bgFilter !== '' || $outcomeFilter !== '')
    ? $fromDate
    : date('Y-m-d', strtotime('-30 days'));
$pendingHistory = bbms_get_pending_stock_history([
    'from_date' => $historyFrom,
    'to_date' => $toDate,
    'blood_group' => $bgFilter,
    'outcome' => $outcomeFilter,
    'q' => $qFilter,
    'limit' => 200,
]);
$histApproved = 0;
$histRejected = 0;
$histPending = 0;
foreach ($pendingHistory as $hr) {
    if (($hr['resolved_status'] ?? '') === 'Available') {
        $histApproved++;
    } elseif (($hr['resolved_status'] ?? '') === 'Discarded') {
        $histRejected++;
    } elseif (($hr['current_status'] ?? '') === 'Testing Pending') {
        $histPending++;
    }
}

$page_title = 'Pending Stock (پینڈنگ اسٹاک)';
$page_subtitle = 'Blood bags awaiting verification/approval before entering Available Stock';
$breadcrumbs = [['label' => 'Pending Stock']];
$page_actions = '<div class="d-flex gap-2">'
    . (has_perm('inventory.create') ? '<a href="' . e(url('pages/stock_purchase.php')) . '" class="btn btn-sm btn-primary"><i class="bi bi-bag-plus me-1"></i>Buy Stock (Bulk In)</a>' : '')
    . '<a href="' . e(url('pages/inventory.php?status=Available')) . '" class="btn btn-sm btn-outline-success"><i class="bi bi-droplet-half me-1"></i>Available Stock</a>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3 mb-3">
    <div class="col-md-4">
        <div class="bbms-stat-card border-warning">
            <div class="text-muted small">Total Pending Stock (پینڈنگ اسٹاک)</div>
            <div class="fs-2 fw-bold text-warning"><?= count($allPendingUnits) ?></div>
            <div class="small text-muted">Not yet in Available Stock or Issue/Sale</div>
        </div>
    </div>
    <div class="col-md-8">
        <div class="bbms-card p-3 h-100 d-flex flex-column justify-content-center">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                <div class="small fw-semibold text-muted">Filter by Blood Group</div>
                <div class="d-flex gap-1 align-items-center flex-wrap">
                    <a href="<?= e(url('pages/pending_stock.php?from=' . urlencode(date('d/m/Y', strtotime('-6 days'))) . '&to=' . urlencode(date('d/m/Y')))) ?>#pendingHistorySection"
                       class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.75rem;">
                        <i class="bi bi-calendar-week me-1"></i>Last 7 Days History
                    </a>
                    <button type="button" class="btn btn-sm <?= $hasSearchFilter ? 'btn-dark' : 'btn-outline-dark' ?>" id="btnTogglePsSearch">
                        <i class="bi bi-search me-1"></i>Search / Filter
                    </button>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a href="<?= e(url('pages/pending_stock.php')) ?>" class="btn btn-sm <?= ($bgFilter === '' && !$hasSearchFilter) ? 'btn-dark' : 'btn-outline-secondary' ?>">
                    All <span class="badge bg-warning text-dark ms-1"><?= count($allPendingUnits) ?></span>
                </a>
                <?php if ($supplierFilter !== ''): ?>
                <span class="badge bg-primary d-inline-flex align-items-center gap-2 px-2 py-1" style="font-size:0.8rem;">
                    Supplier: <?= e($supplierFilter) ?> (<?= count($pendingUnits) ?>)
                    <a href="<?= e(url('pages/pending_stock.php')) ?>" class="text-white text-decoration-underline ms-1">Show All</a>
                </span>
                <?php endif; ?>
                <?php foreach ($groupCounts as $gCode => $gQty): ?>
                <a href="<?= e(url('pages/pending_stock.php?blood_group=' . urlencode($gCode))) ?>" class="btn btn-sm <?= $bgFilter === $gCode ? 'btn-danger' : 'btn-outline-danger' ?>">
                    <?= e(format_blood_group($gCode)) ?> <span class="badge bg-light text-dark ms-1"><?= (int)$gQty ?></span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<!-- Search / Date Range / Supplier Filter Panel -->
<div class="bbms-card p-3 mb-3 <?= $hasSearchFilter ? '' : 'd-none' ?>" id="psSearchBox">
    <form method="get" class="row g-2 align-items-end">
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">From Date</label>
            <input type="text" name="from" data-pk-date="1" class="form-control form-control-sm" value="<?= e($fromDate !== '' ? date('d/m/Y', strtotime($fromDate)) : '') ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">To Date</label>
            <input type="text" name="to" data-pk-date="1" class="form-control form-control-sm" value="<?= e($toDate !== '' ? date('d/m/Y', strtotime($toDate)) : '') ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Blood Group</label>
            <select name="blood_group" class="form-select form-select-sm" data-no-search="1">
                <option value="">All Groups</option>
                <?php foreach ($bloodGroups as $bgOpt): ?>
                <option value="<?= e($bgOpt) ?>" <?= $bgFilter === $bgOpt ? 'selected' : '' ?>><?= e(format_blood_group($bgOpt)) ?></option>
                <?php endforeach; ?>
                <option value="FFP" <?= $bgFilter === 'FFP' ? 'selected' : '' ?>>FFP (Plasma)</option>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">History Outcome</label>
            <select name="outcome" class="form-select form-select-sm" data-no-search="1">
                <option value="" <?= $outcomeFilter === '' ? 'selected' : '' ?>>All (Pending + Approved/Rejected)</option>
                <option value="pending" <?= $outcomeFilter === 'pending' ? 'selected' : '' ?>>Still Pending</option>
                <option value="approved" <?= $outcomeFilter === 'approved' ? 'selected' : '' ?>>Approved &rarr; Stock In</option>
                <option value="rejected" <?= $outcomeFilter === 'rejected' ? 'selected' : '' ?>>Rejected / Discarded</option>
            </select>
        </div>
        <div class="col-12 col-md-2">
            <label class="form-label small fw-semibold mb-1">Supplier / Bag # / Staff</label>
            <input type="text" name="q" class="form-control form-control-sm" value="<?= e($qFilter) ?>" placeholder="Supplier, bag #, staff...">
        </div>
        <div class="col-12 col-md-2 d-flex gap-1">
            <button type="submit" class="btn btn-sm btn-primary flex-fill fw-semibold"><i class="bi bi-search me-1"></i>Search</button>
            <a href="<?= e(url('pages/pending_stock.php')) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
        </div>
    </form>
</div>

<div class="bbms-card border border-warning">
    <div class="bbms-card-header bg-warning-subtle text-dark fw-bold d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-hourglass-split text-warning me-2"></i>Pending Stock Awaiting Approval (پینڈنگ اسٹاک — منظور کر کے دستیاب کریں)</span>
        <span class="badge bg-warning text-dark"><?= count($pendingUnits) ?> Bag(s)</span>
    </div>

    <?php if (empty($pendingUnits)): ?>
    <div class="p-5 text-center text-muted">
        <i class="bi bi-check2-circle fs-1 text-success d-block mb-2"></i>
        <div class="fw-semibold mb-1">No Pending Stock bags waiting right now.</div>
        <div class="small mb-3">When you enter bags in <strong>Buy Stock (Bulk In)</strong> and click <strong>Save as Pending Stock</strong>, they will appear here for verification and approval.</div>
        <?php if (has_perm('inventory.create')): ?>
        <a href="<?= e(url('pages/stock_purchase.php')) ?>" class="btn btn-sm btn-primary"><i class="bi bi-bag-plus me-1"></i>Go to Buy Stock (Bulk In)</a>
        <?php endif; ?>
    </div>
    <?php else:
        // Group Pending Stock into Time-wise Batch Boxes (same supplier + same time window within 60s or same donation batch)
        $pendingBatches = [];
        foreach ($pendingUnits as $pu) {
            $uSupNorm = strtolower(trim(preg_replace('/\s+/', ' ', (string)($pu['supplier_name'] ?? ''))));
            $uDonorType = (string)($pu['donor_type'] ?? '');
            $uDt = (string)($pu['created_at'] ?: $pu['collection_datetime']);
            $uTs = (int)strtotime($uDt);
            $uDonId = (int)($pu['donation_id'] ?? 0);

            $placed = false;
            if (!empty($pendingBatches)) {
                $lastIdx = count($pendingBatches) - 1;
                $lastB = $pendingBatches[$lastIdx];
                $sameSupplier = ($lastB['sup_norm'] === $uSupNorm && $lastB['donor_type'] === $uDonorType);
                $sameDon = ($uDonId > 0 && $lastB['donation_id'] === $uDonId);
                $closeTime = (abs($lastB['ref_ts'] - $uTs) <= 60);
                if ($sameSupplier && ($sameDon || $closeTime)) {
                    $pendingBatches[$lastIdx]['units'][] = $pu;
                    $pendingBatches[$lastIdx]['ref_ts'] = min($pendingBatches[$lastIdx]['ref_ts'], $uTs);
                    $bgKey = (string)($pu['confirmed_blood_group'] ?: $pu['initial_blood_group']);
                    $pendingBatches[$lastIdx]['groups'][$bgKey] = ($pendingBatches[$lastIdx]['groups'][$bgKey] ?? 0) + 1;
                    $placed = true;
                }
            }
            if (!$placed) {
                $bgKey = (string)($pu['confirmed_blood_group'] ?: $pu['initial_blood_group']);
                $pendingBatches[] = [
                    'sup_norm' => $uSupNorm,
                    'supplier_name' => (string)($pu['supplier_name'] ?? 'Supplier'),
                    'donor_type' => $uDonorType,
                    'donation_id' => $uDonId,
                    'dt' => $uDt,
                    'ref_ts' => $uTs,
                    'entered_by' => (string)($pu['entered_by'] ?: 'Staff'),
                    'groups' => [$bgKey => 1],
                    'units' => [$pu],
                ];
            }
        }
        $batchThemes = [
            ['border' => '#2563eb', 'bg' => '#eff6ff', 'badge' => 'bg-primary text-white'],
            ['border' => '#d97706', 'bg' => '#fffbeb', 'badge' => 'bg-warning text-dark'],
            ['border' => '#0d9488', 'bg' => '#f0fdfa', 'badge' => 'bg-info text-dark'],
            ['border' => '#7c3aed', 'bg' => '#f5f3ff', 'badge' => 'bg-secondary text-white'],
            ['border' => '#dc2626', 'bg' => '#fef2f2', 'badge' => 'bg-danger text-white'],
            ['border' => '#059669', 'bg' => '#ecfdf5', 'badge' => 'bg-success text-white'],
        ];
    ?>
    <form method="post" id="pendingBulkForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="approve_pending_bulk">
        <div class="p-2 bg-light border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div class="d-flex align-items-center gap-3 flex-wrap">
                <?php if ($canVerifyPending): ?>
                <div class="form-check ms-2 mb-0">
                    <input class="form-check-input" type="checkbox" id="chkAllPending" checked>
                    <label class="form-check-label small fw-semibold" for="chkAllPending">Select All Pending Bags</label>
                </div>
                <?php endif; ?>
                <span class="badge bg-dark-subtle text-dark border"><?= count($pendingBatches) ?> Time-Wise Batch(es)</span>
                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="btnToggleAllBatches">
                    <i class="bi bi-arrows-expand me-1"></i>Expand All
                </button>
            </div>
            <?php if ($canVerifyPending): ?>
            <button type="submit" class="btn btn-sm btn-success fw-semibold">
                <i class="bi bi-check2-circle me-1"></i>Approve Selected &rarr; Move to Available Stock
            </button>
            <?php endif; ?>
        </div>

        <div class="p-2 p-md-3 d-flex flex-column gap-2">
            <?php foreach ($pendingBatches as $bIdx => $batch):
                $theme = $batchThemes[$bIdx % count($batchThemes)];
                $batchCount = count($batch['units']);
                $batchBodyId = 'psBatchBody' . $bIdx;
            ?>
            <div class="rounded overflow-hidden shadow-sm ps-batch-box" style="border: 2px solid <?= e($theme['border']) ?>; background: #fff;">
                <div class="p-2 px-3 d-flex justify-content-between align-items-center flex-wrap gap-2 ps-batch-header"
                     data-target="<?= e($batchBodyId) ?>"
                     style="background: <?= e($theme['bg']) ?>; cursor: pointer;">
                    <div class="d-flex align-items-center flex-wrap gap-2">
                        <?php if ($canVerifyPending): ?>
                        <input type="checkbox" class="form-check-input m-0 ps-batch-chk" data-batch="<?= $bIdx ?>" checked title="Select / deselect all bags in this batch" onclick="event.stopPropagation();">
                        <?php endif; ?>
                        <span class="badge <?= e($theme['badge']) ?>">#<?= $bIdx + 1 ?> &bull; <?= $batchCount ?> Bag(s)</span>
                        <span class="fw-bold text-dark">
                            <?= e($batch['supplier_name']) ?>
                            <span class="fw-normal text-muted small">(<?= e($batch['donor_type'] === 'External Purchase' ? 'Purchased' : 'Donor') ?>)</span>
                        </span>
                        <span class="badge bg-white text-dark border">
                            <i class="bi bi-clock me-1"></i><?= e(format_datetime($batch['dt'])) ?>
                        </span>
                        <span class="small text-muted">By: <strong><?= e($batch['entered_by']) ?></strong></span>
                        <span class="d-inline-flex flex-wrap gap-1 ms-1">
                            <?php foreach ($batch['groups'] as $gCd => $gQty): ?>
                            <span class="badge bg-white text-dark border border-secondary-subtle"><?= e(format_blood_group($gCd)) ?> &times;<?= (int)$gQty ?></span>
                            <?php endforeach; ?>
                        </span>
                    </div>
                    <div class="d-flex align-items-center gap-1" onclick="event.stopPropagation();">
                        <?php if ($canVerifyPending): ?>
                        <button type="submit" form="approveBatchForm<?= $bIdx ?>" class="btn btn-sm btn-success fw-semibold py-0 px-2 text-nowrap" title="Approve all <?= $batchCount ?> bag(s) in this batch">
                            <i class="bi bi-check2-all me-1"></i>Approve Batch (<?= $batchCount ?>)
                        </button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-sm btn-outline-dark py-0 px-2 ps-batch-toggle-btn text-nowrap" data-target="<?= e($batchBodyId) ?>">
                            <i class="bi <?= $supplierFilter !== '' ? 'bi-chevron-up' : 'bi-chevron-down' ?> me-1"></i><?= $supplierFilter !== '' ? 'Close' : 'Open' ?>
                        </button>
                    </div>
                </div>

                <div id="<?= e($batchBodyId) ?>" class="ps-batch-body <?= $supplierFilter !== '' ? '' : 'd-none' ?> border-top">
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0 small">
                            <thead class="table-light">
                                <tr>
                                    <?php if ($canVerifyPending): ?><th style="width:30px;">Pick</th><?php endif; ?>
                                    <th>Date / Time</th>
                                    <th>Bag #</th>
                                    <th>Blood Group</th>
                                    <th>Comp</th>
                                    <th>Screening</th>
                                    <th>Expiry</th>
                                    <th>Notes</th>
                                    <?php if ($canVerifyPending): ?><th>Actions</th><?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($batch['units'] as $pu):
                                    $pBag = bbms_display_bag_no($pu['barcode']);
                                    $pBg = $pu['confirmed_blood_group'] ?: $pu['initial_blood_group'];
                                ?>
                                <tr>
                                    <?php if ($canVerifyPending): ?>
                                    <td><input type="checkbox" class="form-check-input pending-chk ps-unit-chk-<?= $bIdx ?>" data-batch="<?= $bIdx ?>" name="pending_unit_ids[]" value="<?= (int)$pu['id'] ?>" checked></td>
                                    <?php endif; ?>
                                    <td class="text-nowrap"><?= e(format_datetime($pu['created_at'] ?: $pu['collection_datetime'])) ?></td>
                                    <td><?= $pBag !== '' ? '<code>' . e($pBag) . '</code>' : '<span class="text-muted">—</span>' ?></td>
                                    <td><?= blood_group_badge($pBg) ?></td>
                                    <td><span class="badge bg-light text-dark border"><?= e($pu['comp_code']) ?></span></td>
                                    <td><span class="badge bg-light text-dark border"><?= e(bbms_unit_screening_method((int)$pu['id'])) ?></span></td>
                                    <td class="text-nowrap"><?= e(format_date($pu['expiry_date'])) ?></td>
                                    <td class="text-muted"><?= e($pu['notes'] ?: '—') ?></td>
                                    <?php if ($canVerifyPending): ?>
                                    <td>
                                        <div class="d-flex gap-1">
                                            <button type="submit" form="approveSingle<?= (int)$pu['id'] ?>" class="btn btn-sm btn-success py-0 px-2 text-nowrap">Approve</button>
                                            <button type="submit" form="discardSingle<?= (int)$pu['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-2" title="Reject / Discard" onclick="return confirm('Discard this pending bag?');"><i class="bi bi-trash"></i></button>
                                        </div>
                                    </td>
                                    <?php endif; ?>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </form>
    <?php if ($canVerifyPending):
        foreach ($pendingBatches as $bIdx => $batch): ?>
    <form method="post" id="approveBatchForm<?= $bIdx ?>" class="d-none">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="approve_pending_bulk">
        <?php foreach ($batch['units'] as $bPu): ?>
        <input type="hidden" name="pending_unit_ids[]" value="<?= (int)$bPu['id'] ?>">
        <?php endforeach; ?>
    </form>
        <?php endforeach;
        foreach ($pendingUnits as $pu): ?>
    <form method="post" id="approveSingle<?= (int)$pu['id'] ?>" class="d-none">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="approve_pending_unit">
        <input type="hidden" name="unit_id" value="<?= (int)$pu['id'] ?>">
    </form>
    <form method="post" id="discardSingle<?= (int)$pu['id'] ?>" class="d-none">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="discard_pending_unit">
        <input type="hidden" name="unit_id" value="<?= (int)$pu['id'] ?>">
    </form>
    <?php endforeach; endif; ?>
    <?php endif; ?>
</div>

<?php
$recentPurchaseBills = db_fetch_all(
    "SELECT id, expense_code, expense_date, vendor_name, amount, payment_method, description
     FROM expenses
     WHERE is_deleted = 0 AND status != 'Voided'
       AND category IN ('Blood Bags Purchase', 'Blood Stock Purchase')
       AND expense_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
     ORDER BY id DESC LIMIT 12"
);
if ($canVerifyPending && !empty($recentPurchaseBills)):
?>
<div class="bbms-card mt-3">
    <div class="bbms-card-header bg-light">
        <span><i class="bi bi-cash-coin text-warning me-2"></i>Recent Purchase Bills (Last 7 Days) &mdash; Switch Paid Cash &harr; Payment Due</span>
        <span class="text-muted small">Galti se Paid / Cash lag jaye to yahan se ya Party Khata se Due karein</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
                <tr><th>Bill Code</th><th>Date</th><th>Supplier (Party Khata)</th><th>Description</th><th>Method</th><th class="text-end">Amount</th><th>Switch Payment</th></tr>
            </thead>
            <tbody>
                <?php foreach ($recentPurchaseBills as $pb): $isDuePb = stripos((string)$pb['payment_method'], 'Due') !== false; ?>
                <tr>
                    <td><code><?= e($pb['expense_code']) ?></code></td>
                    <td class="text-nowrap"><?= e(format_date($pb['expense_date'])) ?></td>
                    <td>
                        <a href="<?= e(url('pages/party_ledger.php?mode=party&party=' . urlencode((string)$pb['vendor_name']))) ?>" class="fw-semibold text-decoration-none">
                            <?= e($pb['vendor_name'] ?: 'General Supplier') ?>
                        </a>
                    </td>
                    <td class="text-muted"><?= e($pb['description']) ?></td>
                    <td><span class="badge <?= $isDuePb ? 'bg-warning text-dark' : 'bg-success-subtle text-success' ?>"><?= e($pb['payment_method']) ?></span></td>
                    <td class="text-end fw-bold"><?= format_money($pb['amount']) ?></td>
                    <td>
                        <form method="post" class="d-inline" onsubmit="return confirm('Switch <?= e($pb['expense_code']) ?> payment method?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="switch_pending_expense_payment">
                            <input type="hidden" name="expense_id" value="<?= (int)$pb['id'] ?>">
                            <input type="hidden" name="new_method" value="<?= $isDuePb ? 'Cash' : 'Payment Due' ?>">
                            <button type="submit" class="btn btn-sm <?= $isDuePb ? 'btn-outline-success' : 'btn-outline-warning text-dark' ?> py-0 px-2 text-nowrap">
                                <?= $isDuePb ? 'Switch &rarr; Cash Paid' : 'Switch &rarr; Payment Due' ?>
                            </button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php
?>
<!-- Pending Stock History & Audit Log (tracks bags even after approval/rejection) -->
<div class="bbms-card mt-3" id="pendingHistorySection">
    <div class="bbms-card-header flex-wrap gap-2">
        <span><i class="bi bi-clock-history text-primary me-2"></i>Pending Stock History &amp; Audit Log (پینڈنگ اسٹاک ہسٹری)</span>
        <div class="d-flex gap-1 flex-wrap align-items-center small">
            <span class="badge bg-light text-dark border"><?= ($historyFrom !== '' || $toDate !== '') ? (e($historyFrom !== '' ? format_date($historyFrom) : 'Start') . ' &rarr; ' . e($toDate !== '' ? format_date($toDate) : 'Today')) : 'Filtered' ?></span>
            <span class="badge bg-success-subtle text-success border">Approved: <?= $histApproved ?></span>
            <span class="badge bg-danger-subtle text-danger border">Rejected: <?= $histRejected ?></span>
            <span class="badge bg-warning-subtle text-dark border">Still Pending: <?= $histPending ?></span>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
                <tr>
                    <th>Pending Entered</th>
                    <th>Bag #</th>
                    <th>Group / Comp</th>
                    <th>Supplier / Source</th>
                    <th>Pending Outcome</th>
                    <th>Current Stock Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pendingHistory as $hr):
                    $hBag = bbms_display_bag_no($hr['barcode']);
                    $resStatus = (string)($hr['resolved_status'] ?? '');
                ?>
                <tr>
                    <td class="text-nowrap">
                        <div><?= e(format_datetime($hr['pending_at'])) ?></div>
                        <small class="text-muted">By: <?= e($hr['pending_by']) ?></small>
                    </td>
                    <td><?= $hBag !== '' ? '<code>' . e($hBag) . '</code>' : '<span class="text-muted">—</span>' ?></td>
                    <td><?= blood_group_badge($hr['blood_group']) ?> <span class="badge bg-light text-dark border"><?= e($hr['comp_code']) ?></span></td>
                    <td>
                        <div class="fw-semibold"><?= e($hr['supplier_name']) ?></div>
                        <?php if (!empty($hr['notes'])): ?><small class="text-muted"><?= e($hr['notes']) ?></small><?php endif; ?>
                    </td>
                    <td>
                        <?php if ($resStatus === 'Available'): ?>
                            <span class="badge bg-success">Approved &rarr; Stock In</span>
                            <div class="text-muted" style="font-size:0.72rem;"><?= e(format_datetime($hr['resolved_at'])) ?> &bull; <?= e($hr['resolved_by'] ?: 'Staff') ?></div>
                        <?php elseif ($resStatus === 'Discarded'): ?>
                            <span class="badge bg-danger">Rejected / Discarded</span>
                            <div class="text-muted" style="font-size:0.72rem;"><?= e(format_datetime($hr['resolved_at'])) ?> &bull; <?= e($hr['resolved_by'] ?: 'Staff') ?></div>
                        <?php elseif ($hr['current_status'] === 'Testing Pending'): ?>
                            <span class="badge bg-warning text-dark">Still Pending Approval</span>
                        <?php else: ?>
                            <span class="badge bg-secondary-subtle text-dark"><?= e($hr['current_status']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?= status_badge($hr['current_status']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($pendingHistory)): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">No Pending Stock records found for the selected filter / date range.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
    const chkAll = document.getElementById("chkAllPending");
    const batchChks = document.querySelectorAll(".ps-batch-chk");
    if (chkAll) {
        chkAll.addEventListener("change", function() {
            document.querySelectorAll(".pending-chk").forEach(cb => cb.checked = chkAll.checked);
            batchChks.forEach(cb => cb.checked = chkAll.checked);
        });
    }
    batchChks.forEach(function(bChk) {
        bChk.addEventListener("change", function() {
            const bIdx = this.getAttribute("data-batch");
            document.querySelectorAll(".ps-unit-chk-" + bIdx).forEach(cb => cb.checked = bChk.checked);
        });
    });
    function setBatchOpen(bodyEl, open) {
        if (!bodyEl) return;
        bodyEl.classList.toggle("d-none", !open);
        const btn = document.querySelector(".ps-batch-toggle-btn[data-target=\"" + bodyEl.id + "\"]");
        if (btn) {
            btn.innerHTML = open
                ? "<i class=\"bi bi-chevron-up me-1\"></i>Close"
                : "<i class=\"bi bi-chevron-down me-1\"></i>Open";
        }
    }
    document.querySelectorAll(".ps-batch-header, .ps-batch-toggle-btn").forEach(function(el) {
        el.addEventListener("click", function() {
            const targetId = this.getAttribute("data-target");
            const bodyEl = targetId ? document.getElementById(targetId) : null;
            if (!bodyEl) return;
            setBatchOpen(bodyEl, bodyEl.classList.contains("d-none"));
        });
    });
    const btnToggleAll = document.getElementById("btnToggleAllBatches");
    if (btnToggleAll) {
        let allExpanded = false;
        btnToggleAll.addEventListener("click", function() {
            allExpanded = !allExpanded;
            document.querySelectorAll(".ps-batch-body").forEach(b => setBatchOpen(b, allExpanded));
            btnToggleAll.innerHTML = allExpanded
                ? "<i class=\"bi bi-arrows-collapse me-1\"></i>Collapse All"
                : "<i class=\"bi bi-arrows-expand me-1\"></i>Expand All";
        });
    }
    const btnSearch = document.getElementById("btnTogglePsSearch");
    const boxSearch = document.getElementById("psSearchBox");
    if (btnSearch && boxSearch) {
        btnSearch.addEventListener("click", function() {
            const opening = boxSearch.classList.contains("d-none");
            boxSearch.classList.toggle("d-none");
            if (opening) {
                const qInp = boxSearch.querySelector("input[name=\"q\"]");
                if (qInp) qInp.focus();
            }
        });
    }
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
