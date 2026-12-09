<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_any_perm(['components.view', 'inventory.create', 'issues.issue']);

bbms_simple_defaults_ensure();
bbms_separation_ensure();
$bloodGroups = get_blood_groups();
$paymentMethods = get_lookups('payment_method');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    require_any_perm(['components.create', 'inventory.create', 'issues.issue']);

    $subToken = $_POST['sub_token'] ?? '';
    if (!consume_submission_token('separation_only', $subToken)) {
        set_flash('warning', 'Duplicate submission prevented.');
        redirect('pages/separation_only.php');
    }

    try {
        $uid = (int)current_user()['id'];
        $res = bbms_process_separation_only($_POST, $uid);
        $parts = [];
        if ($res['issued_count'] > 0) {
            $parts[] = 'Issued: ' . implode(', ', $res['issued_list']) . " ({$res['issued_count']} bag)";
        }
        if ($res['reserved_count'] > 0) {
            $parts[] = 'Reserved -> Available Stock: ' . implode(', ', $res['reserved_list']) . " ({$res['reserved_count']} bag)";
        }
        $billNote = $res['fee_amount'] > 0 ? ' | Fee: ' . format_money($res['fee_amount']) . " ({$res['payment_method']})" : '';
        set_flash('success', "Separation Only ({$res['sep_code']}) saved for {$res['hospital_name']} — " . implode(' | ', $parts) . $billNote);
        redirect('pages/separation_only.php?saved=' . urlencode($res['sep_code']));
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
        redirect('pages/separation_only.php');
    }
}

$hospitals = db_fetch_all(
    "SELECT id, hospital_code, hospital_name, contact_phone
     FROM hospitals
     WHERE is_deleted = 0 AND status = 'Active' AND hospital_name != 'Walk-In / Direct Counter'
     ORDER BY hospital_name ASC"
);

$recentSeps = db_fetch_all(
    "SELECT sl.*, COALESCE(u.full_name, 'Staff') AS operator_name
     FROM separation_only_logs sl
     LEFT JOIN users u ON u.id = sl.created_by
     ORDER BY sl.id DESC LIMIT 20"
);

$page_title = 'Separation Only (Component Separation)';
$page_subtitle = 'سیپریشن سروس — Separate Whole Blood into PCV, FFP, PLT (Issue to Hospital & Reserve leftover to Available Stock)';
$breadcrumbs = [['label' => 'Separation Only']];
$page_actions = '<div class="d-flex gap-2">'
    . '<a href="' . e(url('pages/components.php')) . '" class="btn btn-sm btn-outline-secondary"><i class="bi bi-layers me-1"></i>Lab Component Processing</a>'
    . '<a href="' . e(url('pages/dashboard.php')) . '" class="btn btn-sm btn-outline-dark"><i class="bi bi-house-heart me-1"></i>Home</a>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="bbms-card p-3 p-md-4 border border-primary-subtle">
            <h5 class="fw-bold mb-3"><i class="bi bi-layers-half text-danger me-2"></i>Separation Only Entry</h5>
            <form method="post" id="sepOnlyForm">
                <?= csrf_field() ?>
                <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('separation_only')) ?>">

                <!-- Hospital Name -->
                <div class="mb-3">
                    <label class="form-label small fw-bold">1. Hospital Name *</label>
                    <select name="hospital_id" id="sepHospSelect" class="form-select form-select-sm mb-2">
                        <option value="0">-- Select Hospital / Party --</option>
                        <option value="__custom__">+ Type New Hospital Name (نیا ہسپتال لکھیں)</option>
                        <?php foreach ($hospitals as $hp):
                            $ph = ($hp['contact_phone'] && $hp['contact_phone'] !== '—' && $hp['contact_phone'] !== '0000-0000000') ? " ({$hp['contact_phone']})" : '';
                        ?>
                        <option value="<?= (int)$hp['id'] ?>"><?= e($hp['hospital_name']) ?> [<?= e($hp['hospital_code']) ?>]<?= e($ph) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="row g-2">
                        <div class="col-7">
                            <input type="text" name="custom_hospital_name" id="sepCustomHosp" class="form-control form-control-sm" placeholder="Or type Hospital Name directly...">
                        </div>
                        <div class="col-5">
                            <input type="text" name="custom_hospital_phone" class="form-control form-control-sm" placeholder="Phone (optional)">
                        </div>
                    </div>
                </div>

                <!-- Quantity & Blood Group -->
                <div class="row g-2 mb-3">
                    <div class="col-md-5">
                        <label class="form-label small fw-bold">2. Quantity (1, 2, 3...) *</label>
                        <div class="input-group input-group-sm">
                            <button type="button" class="btn btn-outline-secondary sep-qty-preset" data-qty="1">1</button>
                            <button type="button" class="btn btn-outline-secondary sep-qty-preset" data-qty="2">2</button>
                            <button type="button" class="btn btn-outline-secondary sep-qty-preset" data-qty="3">3</button>
                            <input type="number" name="quantity" id="sepQtyInput" class="form-control text-center fw-bold" value="1" min="1" max="50" required>
                        </div>
                    </div>
                    <div class="col-md-7">
                        <label class="form-label small fw-bold">Blood Group <span class="text-muted fw-normal">(for Reserved PCV / PLT)</span></label>
                        <select name="blood_group" id="sepBgSelect" class="form-select form-select-sm">
                            <option value="">-- General / FFP Only --</option>
                            <?php foreach ($bloodGroups as $bg): ?>
                            <option value="<?= e($bg) ?>"><?= e(format_blood_group($bg)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Issue (PCV, FFP, PLT) -->
                <div class="mb-3 p-2 px-3 rounded border bg-light">
                    <label class="form-label small fw-bold text-danger mb-2">3. Issue (Hand back to Hospital) — ایشو کریں</label>
                    <div class="d-flex flex-wrap gap-2">
                        <?php foreach (['PCV' => 'PCV (PRBC)', 'FFP' => 'FFP (Plasma)', 'PLT' => 'PLT (Platelets)'] as $code => $lbl): ?>
                        <div>
                            <input type="checkbox" class="btn-check" name="issue_components[]" id="iss_<?= $code ?>" value="<?= $code ?>">
                            <label class="btn btn-sm btn-outline-danger fw-semibold px-3" for="iss_<?= $code ?>"><?= e($lbl) ?></label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Reserved (PCV, FFP, PLT) -> Available Stock -->
                <div class="mb-3 p-2 px-3 rounded border border-success-subtle bg-success-subtle">
                    <label class="form-label small fw-bold text-success mb-1">4. Reserved (Keep in Available Stock) — اسٹاک میں رکھیں</label>
                    <div class="small text-muted mb-2">Selected items below are automatically added to <strong>Available Stock</strong> (FFP stays in separate FFP stock).</div>
                    <div class="d-flex flex-wrap gap-2">
                        <?php foreach (['PCV' => 'PCV (PRBC)', 'FFP' => 'FFP (Plasma)', 'PLT' => 'PLT (Platelets)'] as $code => $lbl): ?>
                        <div>
                            <input type="checkbox" class="btn-check sep-res-chk" name="reserved_components[]" id="res_<?= $code ?>" value="<?= $code ?>">
                            <label class="btn btn-sm btn-outline-success fw-semibold px-3" for="res_<?= $code ?>"><?= e($lbl) ?></label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Payment & Fee -->
                <div class="row g-2 mb-3">
                    <div class="col-md-5">
                        <label class="form-label small fw-bold">5. Payment *</label>
                        <select name="payment_method" id="sepPayMethod" class="form-select form-select-sm">
                            <option value="Cash">Cash</option>
                            <option value="Bank Transfer">Bank Transfer</option>
                            <option value="Due">Due (کھاتہ / ادھار)</option>
                            <?php foreach ($paymentMethods as $pm):
                                $lbl = $pm['item_label'];
                                if (in_array($lbl, ['Cash', 'Bank Transfer', 'Due'], true)) continue;
                            ?>
                            <option value="<?= e($lbl) ?>"><?= e($lbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold">Fee Amount (<?= e(setting('currency_symbol', 'PKR')) ?>)</label>
                        <input type="number" step="0.01" min="0" name="fee_amount" class="form-control form-control-sm" value="0" placeholder="0.00">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Received By</label>
                        <input type="text" name="received_by" class="form-control form-control-sm" placeholder="Name">
                    </div>
                </div>

                <!-- Remarks -->
                <div class="mb-3">
                    <label class="form-label small fw-bold">6. Remarks</label>
                    <textarea name="remarks" rows="2" class="form-control form-control-sm" placeholder="Optional remarks, bag reference, or notes..."></textarea>
                </div>

                <button type="submit" class="btn btn-blood btn-lg w-100 fw-semibold">
                    <i class="bi bi-check2-circle me-2"></i>Save Separation &amp; Update Stock
                </button>
            </form>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="bbms-card">
            <div class="bbms-card-header">
                <span><i class="bi bi-clock-history text-primary me-2"></i>Recent Separation Only Records</span>
                <span class="badge bg-dark"><?= count($recentSeps) ?></span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 small">
                    <thead class="table-light">
                        <tr>
                            <th>Code / Date</th>
                            <th>Hospital</th>
                            <th>Qty</th>
                            <th>Issue / Reserved</th>
                            <th>Payment</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentSeps as $sr): ?>
                        <tr>
                            <td class="text-nowrap">
                                <code><?= e($sr['sep_code']) ?></code>
                                <div class="text-muted" style="font-size:0.7rem;"><?= e(format_date($sr['created_at'])) ?></div>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= e($sr['hospital_name']) ?></div>
                                <?php if (!empty($sr['remarks'])): ?><div class="text-muted" style="font-size:0.72rem;"><?= e($sr['remarks']) ?></div><?php endif; ?>
                            </td>
                            <td>
                                <span class="fw-bold"><?= (int)$sr['quantity'] ?></span>
                                <?php if (!empty($sr['blood_group'])): ?><div><?= blood_group_badge($sr['blood_group']) ?></div><?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($sr['issued_components'])): ?>
                                    <div><span class="badge bg-danger-subtle text-danger border border-danger-subtle">Iss: <?= e($sr['issued_components']) ?></span></div>
                                <?php endif; ?>
                                <?php if (!empty($sr['reserved_components'])): ?>
                                    <div class="mt-1"><span class="badge bg-success-subtle text-success border border-success-subtle">Res: <?= e($sr['reserved_components']) ?></span></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= format_money($sr['fee_amount']) ?></div>
                                <span class="badge <?= stripos($sr['payment_method'], 'Due') !== false ? 'bg-warning text-dark' : 'bg-light text-dark border' ?>"><?= e($sr['payment_method']) ?></span>
                            </td>
                            <td>
                                <?php if (!empty($sr['invoice_id']) && !empty($sr['issue_id'])): ?>
                                <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$sr['issue_id'])) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" title="Print Bill"><i class="bi bi-receipt"></i></a>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($recentSeps)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No Separation Only entries yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const qtyInput = document.getElementById("sepQtyInput");
    document.querySelectorAll(".sep-qty-preset").forEach(function(btn){
        btn.addEventListener("click", function(){
            qtyInput.value = this.getAttribute("data-qty");
        });
    });

    const hospSel = document.getElementById("sepHospSelect");
    const hospCustom = document.getElementById("sepCustomHosp");
    hospSel.addEventListener("change", function(){
        if (this.value === "__custom__") {
            hospCustom.focus();
            hospCustom.classList.add("border-primary");
        } else {
            hospCustom.classList.remove("border-primary");
            if (this.value !== "0") hospCustom.value = "";
        }
    });
    hospCustom.addEventListener("input", function(){
        if (this.value.trim() !== "") hospSel.value = "__custom__";
    });
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
