<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_any_perm(['reports.view', 'users.view', 'finance.view']);

bbms_simple_defaults_ensure();
bbms_staff_salary_ensure();

$monthParam = trim((string)($_GET['month'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
    // On days 1-5 of a new month, default to previous month if user hasn't picked one, or current month? Use current month with quick Last Month button
    $monthParam = ((int)date('j') <= 5) ? date('Y-m', strtotime('first day of last month')) : date('Y-m');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $uid = (int)current_user()['id'];
    $postMonth = trim((string)($_POST['salary_month'] ?? $monthParam));
    if (!preg_match('/^\d{4}-\d{2}$/', $postMonth)) {
        $postMonth = $monthParam;
    }

    if ($action === 'save_staff_profile') {
        require_any_perm(['users.view', 'finance.create', 'reports.view']);
        try {
            $pid = (int)($_POST['profile_id'] ?? 0);
            $name = trim(preg_replace('/\s+/', ' ', (string)($_POST['staff_name'] ?? '')));
            $role = trim((string)($_POST['role_title'] ?? 'Staff')) ?: 'Staff';
            $phone = trim((string)($_POST['phone'] ?? ''));
            $salary = max(0.0, round((float)($_POST['monthly_salary'] ?? 0), 2));
            $isActive = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1;
            if ($name === '') {
                throw new RuntimeException('Please enter Worker / Staff Name.');
            }
            if ($pid > 0) {
                db_exec(
                    "UPDATE staff_payroll_profiles SET staff_name = ?, role_title = ?, phone = ?, monthly_salary = ?, is_active = ? WHERE id = ?",
                    [$name, $role, $phone, $salary, $isActive ? 1 : 0, $pid],
                    'sssdii'
                );
                audit_log('STAFF_SALARY_PROFILE_UPDATED', 'finance', $pid, $name, null, ['salary' => $salary, 'role' => $role]);
                set_flash('success', "Updated salary profile for '{$name}' (" . format_money($salary) . "/month).");
            } else {
                $newId = db_insert(
                    "INSERT INTO staff_payroll_profiles (staff_name, role_title, phone, monthly_salary, is_active) VALUES (?, ?, ?, ?, 1)",
                    [$name, $role, $phone, $salary]
                );
                audit_log('STAFF_SALARY_PROFILE_CREATED', 'finance', $newId, $name, null, ['salary' => $salary, 'role' => $role]);
                set_flash('success', "Added '{$name}' to Staff Salary list (" . format_money($salary) . "/month).");
            }
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/staff_salary.php?month=' . urlencode($postMonth));
    } elseif ($action === 'record_salary_payment') {
        require_any_perm(['finance.create', 'reports.view', 'users.view']);
        try {
            $pid = (int)($_POST['profile_id'] ?? 0);
            $prof = db_fetch_one("SELECT * FROM staff_payroll_profiles WHERE id = ?", [$pid], 'i');
            if (!$prof) {
                throw new RuntimeException('Staff profile not found.');
            }
            $payAmt = round((float)($_POST['paid_amount'] ?? 0), 2);
            $bonus = max(0.0, round((float)($_POST['bonus_amount'] ?? 0), 2));
            $deduct = max(0.0, round((float)($_POST['deduction_amount'] ?? 0), 2));
            $method = trim((string)($_POST['payment_method'] ?? 'Cash')) ?: 'Cash';
            $payDate = bbms_parse_date((string)($_POST['payment_date'] ?? ''), date('Y-m-d')) ?: date('Y-m-d');
            $notes = trim((string)($_POST['notes'] ?? ''));
            if ($payAmt <= 0) {
                throw new RuntimeException('Please enter a Paid Amount greater than 0.');
            }
            $payId = db_insert(
                "INSERT INTO staff_salary_payments (profile_id, salary_month, base_salary, bonus_amount, deduction_amount, paid_amount, payment_method, payment_date, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$pid, $postMonth, (float)$prof['monthly_salary'], $bonus, $deduct, $payAmt, $method, $payDate, $notes, $uid]
            );
            audit_log('STAFF_SALARY_PAID', 'finance', $payId, (string)$prof['staff_name'], null, ['month' => $postMonth, 'paid' => $payAmt, 'method' => $method]);
            set_flash('success', "Recorded salary payment of " . format_money($payAmt) . " for '{$prof['staff_name']}' ({$postMonth}) [Record Only].");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/staff_salary.php?month=' . urlencode($postMonth));
    } elseif ($action === 'delete_salary_payment') {
        require_any_perm(['finance.approve', 'reports.view', 'users.view']);
        try {
            $payId = (int)($_POST['payment_id'] ?? 0);
            $pm = db_fetch_one("SELECT * FROM staff_salary_payments WHERE id = ? AND is_deleted = 0", [$payId], 'i');
            if (!$pm) {
                throw new RuntimeException('Salary payment entry not found.');
            }
            db_exec("UPDATE staff_salary_payments SET is_deleted = 1 WHERE id = ?", [$payId], 'i');
            audit_log('STAFF_SALARY_PAYMENT_DELETED', 'finance', $payId, (string)$pm['salary_month'], ['paid' => $pm['paid_amount']], ['is_deleted' => 1]);
            set_flash('info', 'Removed salary payment entry (' . format_money($pm['paid_amount']) . ').');
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/staff_salary.php?month=' . urlencode($postMonth));
    } elseif ($action === 'sync_system_users') {
        require_any_perm(['users.view', 'reports.view']);
        $activeUsers = db_fetch_all(
            "SELECT u.id, u.full_name, u.phone, COALESCE(r.role_name, 'Staff') AS role_name
             FROM users u LEFT JOIN roles r ON r.id = u.role_id
             WHERE u.is_deleted = 0 AND u.status = 'active'"
        );
        $added = 0;
        foreach ($activeUsers as $au) {
            $exists = db_fetch_val("SELECT id FROM staff_payroll_profiles WHERE user_id = ? LIMIT 1", [(int)$au['id']], 'i');
            if (!$exists) {
                db_insert(
                    "INSERT INTO staff_payroll_profiles (user_id, staff_name, role_title, phone, monthly_salary, is_active) VALUES (?, ?, ?, ?, 0.00, 1)",
                    [(int)$au['id'], (string)$au['full_name'], (string)$au['role_name'], (string)($au['phone'] ?? '')]
                );
                $added++;
            }
        }
        set_flash('success', $added > 0 ? "Synced {$added} new system user(s) to Staff Salary list." : 'All active system users are already in the list.');
        redirect('pages/staff_salary.php?month=' . urlencode($postMonth));
    }
}

$salaryData = bbms_get_monthly_salary_summary($monthParam);
$sRows = $salaryData['rows'];
$sTot = $salaryData['totals'];
$cashMethods = array_values(array_filter(get_lookups('payment_method'), fn($m) => stripos((string)$m['item_label'], 'Due') === false));
$monthLabel = date('F Y', strtotime($monthParam . '-01'));
$thisMonthYm = date('Y-m');
$lastMonthYm = date('Y-m', strtotime('first day of last month'));

$page_title = 'Staff Salary & Pay Tracker (' . $monthLabel . ')';
$page_subtitle = 'Record-only monthly worker salaries — track Paid, Partial & Pending staff (cash deduction disabled for now)';
$breadcrumbs = [['label' => 'Staff Salary / Pay']];
$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<a href="' . e(url('pages/monthly_report.php?month=' . urlencode($monthParam))) . '" class="btn btn-sm btn-outline-primary fw-semibold"><i class="bi bi-calendar3 me-1"></i>Monthly Report</a>'
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-outline-dark fw-semibold"><i class="bi bi-printer me-1"></i>Print</button>'
    . '</div>';
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="alert alert-info py-2 px-3 small mb-3 d-flex justify-content-between align-items-center flex-wrap gap-2 bbms-no-print">
    <div>
        <i class="bi bi-info-circle-fill me-1"></i>
        <strong>Record-Only Mode (صرف ریکارڈ کے طور پر):</strong> Salary payments yahan record hoti hain aur abhi Daily Cash / Owner Khata se minus nahi hotin.
    </div>
    <form method="post" class="d-inline">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="sync_system_users">
        <input type="hidden" name="salary_month" value="<?= e($monthParam) ?>">
        <button type="submit" class="btn btn-sm btn-outline-dark py-0 px-2 fw-semibold"><i class="bi bi-arrow-repeat me-1"></i>Sync Login Users</button>
    </form>
</div>

<div class="bbms-card p-3 mb-3 bbms-no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-5">
            <form method="get" class="d-flex gap-2 align-items-end flex-wrap">
                <div>
                    <label class="form-label small fw-bold mb-1">Select Salary Month (مہینہ منتخب کریں)</label>
                    <input type="month" name="month" class="form-control form-control-sm fw-bold" value="<?= e($monthParam) ?>" onchange="this.form.submit()">
                </div>
                <a href="<?= e(url('pages/staff_salary.php?month=' . urlencode($lastMonthYm))) ?>" class="btn btn-sm <?= $monthParam === $lastMonthYm ? 'btn-dark fw-semibold' : 'btn-outline-secondary' ?>">Last Month</a>
                <a href="<?= e(url('pages/staff_salary.php?month=' . urlencode($thisMonthYm))) ?>" class="btn btn-sm <?= $monthParam === $thisMonthYm ? 'btn-dark fw-semibold' : 'btn-outline-secondary' ?>">This Month</a>
            </form>
        </div>
        <div class="col-md-7 text-md-end">
            <button type="button" class="btn btn-sm btn-primary fw-semibold" id="btnAddStaffProfile">
                <i class="bi bi-person-plus me-1"></i>+ Add Worker / Staff (نیا ورکر شامل کریں)
            </button>
        </div>
    </div>
</div>

<!-- SUMMARY CARDS -->
<div class="row g-2 mb-3">
    <div class="col-6 col-md-3">
        <div class="bbms-card p-3 h-100 border border-primary-subtle">
            <div class="small fw-semibold text-muted">Total Staff (<?= e($monthLabel) ?>)</div>
            <div class="fs-4 fw-bold text-dark"><?= (int)$sTot['staff_count'] ?></div>
            <div class="small text-muted">Paid: <strong class="text-success"><?= (int)$sTot['paid_count'] ?></strong> &bull; Pending: <strong class="text-danger"><?= (int)$sTot['pending_count'] ?></strong></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-card p-3 h-100 border border-dark-subtle">
            <div class="small fw-semibold text-muted">Total Monthly Payroll</div>
            <div class="fs-4 fw-bold text-dark"><?= format_money($sTot['payroll_total']) ?></div>
            <div class="small text-muted">Base + Bonus - Deduction</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-card p-3 h-100 border border-success-subtle bg-success-subtle bg-opacity-10">
            <div class="small fw-semibold text-success">Paid This Month (ادا شدہ)</div>
            <div class="fs-4 fw-bold text-success"><?= format_money($sTot['paid_total']) ?></div>
            <div class="small text-muted">Record Only</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-card p-3 h-100 border border-danger-subtle bg-danger-subtle bg-opacity-10">
            <div class="small fw-semibold text-danger">Remaining / Pending (بقایا)</div>
            <div class="fs-4 fw-bold text-danger"><?= format_money($sTot['remaining_total']) ?></div>
            <div class="small text-muted">To Pay Staff</div>
        </div>
    </div>
</div>

<!-- STAFF SALARY TABLE -->
<div class="bbms-card">
    <div class="bbms-card-header fw-bold">
        <span><i class="bi bi-wallet2 text-primary me-2"></i>Staff Salary Sheet &mdash; <?= e($monthLabel) ?></span>
        <span class="badge bg-dark"><?= count($sRows) ?> Staff</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" style="font-size:0.9rem;" data-no-sort="1">
            <thead class="table-light">
                <tr>
                    <th style="width:42px;">#</th>
                    <th>Worker / Staff Name</th>
                    <th>Role / Phone</th>
                    <th class="text-end">Monthly Salary</th>
                    <th class="text-end text-success">Paid (<?= e($monthParam) ?>)</th>
                    <th class="text-end text-danger">Remaining</th>
                    <th class="text-center">Status</th>
                    <th>Payment Details</th>
                    <th class="text-center bbms-no-print">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($sRows as $idx => $sr):
                    $pr = $sr['profile'];
                    $stBadge = match ($sr['status']) {
                        'Paid' => 'bg-success text-white',
                        'Partial' => 'bg-warning text-dark',
                        'Pending' => 'bg-danger text-white',
                        default => 'bg-secondary-subtle text-dark',
                    };
                ?>
                <tr>
                    <td class="text-muted fw-semibold"><?= $idx + 1 ?></td>
                    <td class="fw-bold text-dark fs-6"><?= e($pr['staff_name']) ?></td>
                    <td>
                        <span class="badge bg-light text-dark border"><?= e($pr['role_title']) ?></span>
                        <?php if (!empty($pr['phone'])): ?><div class="small text-muted"><?= e($pr['phone']) ?></div><?php endif; ?>
                    </td>
                    <td class="text-end fw-semibold"><?= format_money($sr['base_salary']) ?></td>
                    <td class="text-end fw-bold text-success"><?= $sr['paid'] > 0 ? format_money($sr['paid']) : '—' ?></td>
                    <td class="text-end fw-bold <?= $sr['remaining'] > 0.009 ? 'text-danger' : 'text-muted' ?>"><?= $sr['remaining'] > 0.009 ? format_money($sr['remaining']) : 'PKR 0.00' ?></td>
                    <td class="text-center"><span class="badge <?= $stBadge ?> px-2 py-1"><?= e($sr['status']) ?></span></td>
                    <td class="small">
                        <?php if (empty($sr['payments'])): ?>
                            <span class="text-muted">No payment yet</span>
                        <?php else: foreach ($sr['payments'] as $pm): ?>
                            <div class="d-flex align-items-center justify-content-between gap-2 border-bottom py-1">
                                <div>
                                    <strong><?= format_money($pm['paid_amount']) ?></strong> (<?= e($pm['payment_method']) ?>)
                                    &bull; <span class="text-muted"><?= e(format_date($pm['payment_date'])) ?></span>
                                    <?php if (!empty($pm['notes'])): ?><div class="text-muted" style="font-size:0.74rem;"><?= e($pm['notes']) ?></div><?php endif; ?>
                                </div>
                                <form method="post" class="d-inline bbms-no-print" onsubmit="return confirm('Delete this salary payment entry (<?= e(format_money($pm['paid_amount'])) ?>)?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_salary_payment">
                                    <input type="hidden" name="salary_month" value="<?= e($monthParam) ?>">
                                    <input type="hidden" name="payment_id" value="<?= (int)$pm['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" title="Delete Payment"><i class="bi bi-trash"></i></button>
                                </form>
                            </div>
                        <?php endforeach; endif; ?>
                    </td>
                    <td class="text-center bbms-no-print">
                        <div class="d-inline-flex gap-1">
                            <button type="button"
                                class="btn btn-sm <?= $sr['remaining'] > 0.009 ? 'btn-success' : 'btn-outline-success' ?> py-0 px-2 fw-semibold btn-pay-salary"
                                data-id="<?= (int)$pr['id'] ?>"
                                data-name="<?= e($pr['staff_name']) ?>"
                                data-rem="<?= number_format($sr['remaining'] > 0 ? $sr['remaining'] : $sr['base_salary'], 2, '.', '') ?>">
                                <i class="bi bi-cash-coin me-1"></i>Pay
                            </button>
                            <button type="button"
                                class="btn btn-sm btn-outline-dark py-0 px-2 btn-edit-staff"
                                data-id="<?= (int)$pr['id'] ?>"
                                data-name="<?= e($pr['staff_name']) ?>"
                                data-role="<?= e($pr['role_title']) ?>"
                                data-phone="<?= e($pr['phone']) ?>"
                                data-salary="<?= number_format((float)$pr['monthly_salary'], 2, '.', '') ?>"
                                data-active="<?= (int)$pr['is_active'] ?>">
                                <i class="bi bi-pencil"></i>
                            </button>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($sRows)): ?>
                <tr><td colspan="9" class="text-center text-muted py-4">No staff members found. Click "+ Add Worker / Staff" above.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Add / Edit Staff Profile Modal -->
<div class="modal fade bbms-no-print" id="ssProfileModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_staff_profile">
                <input type="hidden" name="salary_month" value="<?= e($monthParam) ?>">
                <input type="hidden" name="profile_id" id="ssProfId" value="0">
                <div class="modal-header py-2 bg-light">
                    <h6 class="modal-title fw-bold mb-0" id="ssProfModalTitle">Add Worker / Staff</h6>
                    <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2">
                        <label class="form-label small fw-semibold mb-1">Worker / Staff Name *</label>
                        <input type="text" name="staff_name" id="ssProfName" class="form-control form-control-sm fw-bold" required>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-1">Role / Designation</label>
                            <input type="text" name="role_title" id="ssProfRole" class="form-control form-control-sm" value="Staff" placeholder="e.g. Lab Tech, Guard">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-1">Phone</label>
                            <input type="text" name="phone" id="ssProfPhone" class="form-control form-control-sm" placeholder="0300-...">
                        </div>
                    </div>
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-1">Monthly Salary (PKR) *</label>
                            <input type="number" step="0.01" min="0" name="monthly_salary" id="ssProfSalary" class="form-control form-control-sm fw-bold" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-1">Status</label>
                            <select name="is_active" id="ssProfActive" class="form-select form-select-sm" data-no-search="1">
                                <option value="1">Active</option>
                                <option value="0">Inactive</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-sm btn-primary fw-semibold">Save Staff Profile</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Pay Salary Modal -->
<div class="modal fade bbms-no-print" id="ssPayModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="record_salary_payment">
                <input type="hidden" name="salary_month" value="<?= e($monthParam) ?>">
                <input type="hidden" name="profile_id" id="ssPayProfId" value="0">
                <div class="modal-header py-2 bg-light">
                    <h6 class="modal-title fw-bold mb-0">Pay Salary &mdash; <span id="ssPayStaffName"></span> (<?= e($monthLabel) ?>)</h6>
                    <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-1">Paid Amount (PKR) *</label>
                            <input type="number" step="0.01" min="1" name="paid_amount" id="ssPayAmt" class="form-control form-control-sm fw-bold" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-1">Payment Method</label>
                            <select name="payment_method" class="form-select form-select-sm" data-no-search="1">
                                <?php foreach ($cashMethods as $cm): ?>
                                <option value="<?= e($cm['item_label']) ?>"><?= e($cm['item_label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-4">
                            <label class="form-label small fw-semibold mb-1">Payment Date</label>
                            <input type="text" data-pk-date="1" name="payment_date" class="form-control form-control-sm" value="<?= e(date('d/m/Y')) ?>" required>
                        </div>
                        <div class="col-4">
                            <label class="form-label small fw-semibold mb-1">Bonus (+)</label>
                            <input type="number" step="0.01" min="0" name="bonus_amount" class="form-control form-control-sm" value="0">
                        </div>
                        <div class="col-4">
                            <label class="form-label small fw-semibold mb-1">Deduction (-)</label>
                            <input type="number" step="0.01" min="0" name="deduction_amount" class="form-control form-control-sm" value="0">
                        </div>
                    </div>
                    <div>
                        <label class="form-label small fw-semibold mb-1">Note / Remarks (Optional)</label>
                        <input type="text" name="notes" class="form-control form-control-sm" placeholder="e.g. Full salary paid / Advance adjusted">
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-sm btn-success fw-semibold"><i class="bi bi-check2-circle me-1"></i>Save Salary Payment</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const profModEl = document.getElementById("ssProfileModal");
    const payModEl = document.getElementById("ssPayModal");
    const profMod = (profModEl && window.bootstrap) ? new bootstrap.Modal(profModEl) : null;
    const payMod = (payModEl && window.bootstrap) ? new bootstrap.Modal(payModEl) : null;

    const btnAdd = document.getElementById("btnAddStaffProfile");
    if (btnAdd && profMod) {
        btnAdd.addEventListener("click", function(){
            document.getElementById("ssProfModalTitle").textContent = "Add Worker / Staff";
            document.getElementById("ssProfId").value = "0";
            document.getElementById("ssProfName").value = "";
            document.getElementById("ssProfRole").value = "Staff";
            document.getElementById("ssProfPhone").value = "";
            document.getElementById("ssProfSalary").value = "0";
            document.getElementById("ssProfActive").value = "1";
            profMod.show();
        });
    }
    document.querySelectorAll(".btn-edit-staff").forEach(function(btn){
        btn.addEventListener("click", function(){
            if (!profMod) return;
            document.getElementById("ssProfModalTitle").textContent = "Edit Staff Salary";
            document.getElementById("ssProfId").value = btn.getAttribute("data-id") || "0";
            document.getElementById("ssProfName").value = btn.getAttribute("data-name") || "";
            document.getElementById("ssProfRole").value = btn.getAttribute("data-role") || "Staff";
            document.getElementById("ssProfPhone").value = btn.getAttribute("data-phone") || "";
            document.getElementById("ssProfSalary").value = btn.getAttribute("data-salary") || "0";
            document.getElementById("ssProfActive").value = btn.getAttribute("data-active") || "1";
            profMod.show();
        });
    });
    document.querySelectorAll(".btn-pay-salary").forEach(function(btn){
        btn.addEventListener("click", function(){
            if (!payMod) return;
            document.getElementById("ssPayProfId").value = btn.getAttribute("data-id") || "0";
            document.getElementById("ssPayStaffName").textContent = btn.getAttribute("data-name") || "";
            document.getElementById("ssPayAmt").value = btn.getAttribute("data-rem") || "";
            payMod.show();
        });
    });
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
