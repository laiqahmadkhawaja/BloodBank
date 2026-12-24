<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('inventory.view');

bbms_consumables_ensure();
$canEdit = has_any_perm(['inventory.create', 'inventory.edit']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!$canEdit) {
        set_flash('danger', 'You do not have permission to manage consumable items.');
        redirect('pages/consumables.php');
    }

    $action = $_POST['action'] ?? '';
    $uid = (int)current_user()['id'];

    if ($action === 'add_item') {
        try {
            $cid = bbms_add_consumable_item(
                (string)($_POST['item_name'] ?? ''),
                (string)($_POST['category'] ?? 'Other'),
                (string)($_POST['unit_label'] ?? 'Pcs'),
                (int)($_POST['opening_qty'] ?? 0),
                (int)($_POST['low_threshold'] ?? 10),
                $uid
            );
            set_flash('success', 'Consumable item added to stock.');
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/consumables.php');
    } elseif ($action === 'adjust_stock') {
        $itemId = (int)($_POST['item_id'] ?? 0);
        $submitMode = $_POST['submit_mode'] ?? 'in';
        $qty = max(1, (int)($_POST['qty'] ?? 1));
        $notes = (string)($_POST['notes'] ?? '');
        try {
            $res = bbms_adjust_consumable_stock($itemId, $submitMode, $qty, $notes, $uid);
            $verb = $submitMode === 'in' ? 'Added' : 'Used / Deducted';
            set_flash('success', "{$verb} {$qty} {$res['unit']} for {$res['name']} (Now in stock: {$res['new_qty']} {$res['unit']}).");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/consumables.php');
    } elseif ($action === 'delete_item') {
        $itemId = (int)($_POST['item_id'] ?? 0);
        db_exec("UPDATE consumable_items SET is_deleted = 1, is_active = 0 WHERE id = ?", [$itemId], 'i');
        audit_log('CONSUMABLE_DELETED', 'inventory', $itemId);
        set_flash('warning', 'Consumable item removed.');
        redirect('pages/consumables.php');
    }
}

$items = bbms_get_consumables();
$movements = db_fetch_all(
    "SELECT cm.*, ci.item_name, ci.unit_label, COALESCE(u.full_name, 'System') AS actor_name
     FROM consumable_movements cm
     INNER JOIN consumable_items ci ON ci.id = cm.consumable_id
     LEFT JOIN users u ON u.id = cm.user_id
     ORDER BY cm.id DESC LIMIT 30"
);

$page_title = 'Consumable Items Stock (CPD Bags & Kits)';
$page_subtitle = 'کنزیومیبل آئٹمز اسٹاک — Track CPD bags, screening kits (HBsAg, HCV, HIV, Malaria, Syphilis), and lab supplies';
$breadcrumbs = [['label' => 'Consumable Items']];
$page_actions = '<div class="d-flex gap-2 flex-wrap">'
    . '<a href="' . e(url('pages/daily_report.php')) . '" class="btn btn-sm btn-outline-success fw-semibold" id="btnConsBackDaily"><i class="bi bi-clipboard2-data me-1"></i>Back to Daily Sheet</a>'
    . '<a href="' . e(url('pages/consumables_history.php')) . '" class="btn btn-sm btn-outline-primary fw-semibold"><i class="bi bi-clock-history me-1"></i>History Chart</a>'
    . '<a href="' . e(url('pages/dashboard.php')) . '" class="btn btn-sm btn-outline-secondary"><i class="bi bi-house-heart me-1"></i>Home</a>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <div class="col-lg-8">
        <?php if ($canEdit): ?>
        <div class="bbms-card p-3 mb-3 border border-primary-subtle">
            <h6 class="fw-bold text-primary mb-2"><i class="bi bi-plus-circle me-1"></i>Add New Consumable Item (نیا آئٹم شامل کریں)</h6>
            <form method="post" class="row g-2 align-items-end">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_item">
                <div class="col-md-4">
                    <label class="form-label small fw-semibold mb-1">Item Name *</label>
                    <input type="text" name="item_name" class="form-control form-control-sm" required placeholder="e.g. Triple CPD Bag / Lancets">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold mb-1">Category</label>
                    <select name="category" class="form-select form-select-sm">
                        <option value="Blood Bag">Blood Bag</option>
                        <option value="Screening Kit" selected>Screening Kit</option>
                        <option value="Lab Supply">Lab Supply</option>
                        <option value="Other">Other</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold mb-1">Unit</label>
                    <input type="text" name="unit_label" class="form-control form-control-sm" value="Kits" placeholder="Bags / Kits / Pcs">
                </div>
                <div class="col-md-1">
                    <label class="form-label small fw-semibold mb-1">Qty</label>
                    <input type="number" name="opening_qty" class="form-control form-control-sm" value="0" min="0">
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-sm btn-primary w-100 fw-semibold">Add Item</button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <div class="bbms-card">
            <div class="bbms-card-header">
                <span><i class="bi bi-box2-heart text-danger me-2"></i>Consumable Stock Levels (موجودہ اسٹاک)</span>
                <span class="badge bg-dark"><?= count($items) ?> Item(s)</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small" id="consStockTable" data-sortable="1">
                    <thead class="table-light">
                        <tr>
                            <th>Item Name</th>
                            <th>Category</th>
                            <th class="text-center">Available Stock</th>
                            <?php if ($canEdit): ?><th data-no-sort="1">Stock In / Use</th><th data-no-sort="1"></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $it):
                            $qty = (int)$it['quantity'];
                            $low = (int)$it['low_threshold'];
                            $badgeCls = $qty === 0 ? 'bg-danger' : ($qty <= $low ? 'bg-warning text-dark' : 'bg-success');
                        ?>
                        <tr>
                            <td class="fw-bold"><?= e($it['item_name']) ?></td>
                            <td><span class="badge bg-light text-dark border"><?= e($it['category']) ?></span></td>
                            <td class="text-center">
                                <span class="badge <?= $badgeCls ?> fs-6 px-3"><?= $qty ?></span>
                                <span class="text-muted ms-1"><?= e($it['unit_label']) ?></span>
                            </td>
                            <?php if ($canEdit): ?>
                            <td>
                                <form method="post" class="d-flex gap-1 align-items-center flex-nowrap">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="adjust_stock">
                                    <input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
                                    <input type="number" name="qty" class="form-control form-control-sm" value="1" min="1" style="width:72px;" required>
                                    <input type="text" name="notes" class="form-control form-control-sm" placeholder="Note..." style="width:110px;">
                                    <button type="submit" name="submit_mode" value="in" class="btn btn-sm btn-success text-nowrap">+ Add</button>
                                    <button type="submit" name="submit_mode" value="out" class="btn btn-sm btn-outline-danger text-nowrap">- Use</button>
                                </form>
                            </td>
                            <td>
                                <form method="post" class="d-inline" onsubmit="return confirm('Remove this consumable item?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_item">
                                    <input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-2" title="Remove"><i class="bi bi-trash"></i></button>
                                </form>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($items)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No consumable items added yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="bbms-card">
            <div class="bbms-card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-clock-history text-primary me-2"></i>Recent Consumable Log</span>
                <a href="<?= e(url('pages/consumables_history.php')) ?>" id="btnConsHistory" class="btn btn-sm btn-outline-primary py-0 px-2 fw-semibold">
                    <i class="bi bi-table me-1"></i>History
                </a>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 small">
                    <thead class="table-light"><tr><th>Date</th><th>Item</th><th>Qty</th><th>Bal</th></tr></thead>
                    <tbody>
                        <?php foreach ($movements as $mv):
                            $chg = (int)$mv['qty_change'];
                        ?>
                        <tr>
                            <td class="text-nowrap text-muted"><?= e(format_date($mv['created_at'])) ?></td>
                            <td>
                                <div class="fw-semibold"><?= e($mv['item_name']) ?></div>
                                <?php if (!empty($mv['notes'])): ?><div class="text-muted" style="font-size:0.72rem;"><?= e($mv['notes']) ?></div><?php endif; ?>
                            </td>
                            <td class="fw-bold <?= $chg >= 0 ? 'text-success' : 'text-danger' ?>"><?= $chg >= 0 ? '+' . $chg : $chg ?></td>
                            <td class="fw-semibold"><?= (int)$mv['qty_after'] ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($movements)): ?><tr><td colspan="4" class="text-center text-muted py-3">No stock movements yet.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
