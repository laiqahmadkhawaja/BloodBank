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
    }
}

$bgFilter = trim((string)($_GET['blood_group'] ?? ''));
$allPendingUnits = bbms_get_pending_stock_units();
$groupCounts = [];
foreach (get_blood_groups() as $bgKey) {
    $groupCounts[$bgKey] = 0;
}
foreach ($allPendingUnits as $pu) {
    $g = (string)($pu['confirmed_blood_group'] ?: $pu['initial_blood_group']);
    $groupCounts[$g] = ($groupCounts[$g] ?? 0) + 1;
}
$groupCounts = array_filter($groupCounts, fn($cnt) => $cnt > 0);

$pendingUnits = ($bgFilter !== '')
    ? array_values(array_filter($allPendingUnits, fn($u) => (($u['confirmed_blood_group'] ?: $u['initial_blood_group']) === $bgFilter)))
    : $allPendingUnits;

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
            <div class="small fw-semibold text-muted mb-2">Filter by Blood Group</div>
            <div class="d-flex flex-wrap gap-2">
                <a href="<?= e(url('pages/pending_stock.php')) ?>" class="btn btn-sm <?= $bgFilter === '' ? 'btn-dark' : 'btn-outline-secondary' ?>">
                    All <span class="badge bg-warning text-dark ms-1"><?= count($allPendingUnits) ?></span>
                </a>
                <?php foreach ($groupCounts as $gCode => $gQty): ?>
                <a href="<?= e(url('pages/pending_stock.php?blood_group=' . urlencode($gCode))) ?>" class="btn btn-sm <?= $bgFilter === $gCode ? 'btn-danger' : 'btn-outline-danger' ?>">
                    <?= e(format_blood_group($gCode)) ?> <span class="badge bg-light text-dark ms-1"><?= (int)$gQty ?></span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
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
    <?php else: ?>
    <form method="post" id="pendingBulkForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="approve_pending_bulk">
        <?php if ($canVerifyPending): ?>
        <div class="p-2 bg-light border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div class="form-check ms-2 mb-0">
                <input class="form-check-input" type="checkbox" id="chkAllPending" checked>
                <label class="form-check-label small fw-semibold" for="chkAllPending">Select All Pending Bags</label>
            </div>
            <button type="submit" class="btn btn-sm btn-success fw-semibold">
                <i class="bi bi-check2-circle me-1"></i>Approve Selected &rarr; Move to Available Stock
            </button>
        </div>
        <?php endif; ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <?php if ($canVerifyPending): ?><th style="width:30px;">Pick</th><?php endif; ?>
                        <th>Date</th>
                        <th>Bag #</th>
                        <th>Blood Group</th>
                        <th>Comp</th>
                        <th>Screening</th>
                        <th>Source / Supplier</th>
                        <th>Expiry</th>
                        <th>Notes</th>
                        <?php if ($canVerifyPending): ?><th>Actions</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingUnits as $pu):
                        $pBag = bbms_display_bag_no($pu['barcode']);
                        $pBg = $pu['confirmed_blood_group'] ?: $pu['initial_blood_group'];
                    ?>
                    <tr>
                        <?php if ($canVerifyPending): ?>
                        <td><input type="checkbox" class="form-check-input pending-chk" name="pending_unit_ids[]" value="<?= (int)$pu['id'] ?>" checked></td>
                        <?php endif; ?>
                        <td class="text-nowrap"><?= e(format_date($pu['collection_datetime'])) ?></td>
                        <td><?= $pBag !== '' ? '<code>' . e($pBag) . '</code>' : '<span class="text-muted">—</span>' ?></td>
                        <td><?= blood_group_badge($pBg) ?></td>
                        <td><span class="badge bg-light text-dark border"><?= e($pu['comp_code']) ?></span></td>
                        <td><span class="badge bg-light text-dark border"><?= e(bbms_unit_screening_method((int)$pu['id'])) ?></span></td>
                        <td>
                            <span class="fw-semibold"><?= e($pu['supplier_name']) ?></span>
                            <span class="text-muted">(<?= e($pu['donor_type'] === 'External Purchase' ? 'Purchased' : 'Donor') ?>)</span>
                        </td>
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
    </form>
    <?php if ($canVerifyPending): foreach ($pendingUnits as $pu): ?>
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
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
    const chkAll = document.getElementById("chkAllPending");
    if (chkAll) {
        chkAll.addEventListener("change", function() {
            document.querySelectorAll(".pending-chk").forEach(cb => cb.checked = chkAll.checked);
        });
    }
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
