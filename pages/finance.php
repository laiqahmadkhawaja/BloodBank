<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('finance.view');

if (!setting('billing_enabled', true)) {
    set_flash('info', 'Finance & Billing module is currently disabled in System Settings.');
    redirect('pages/dashboard.php');
}

$tab = $_GET['tab'] ?? 'invoices';
$dueOnly = isset($_GET['due']) && $_GET['due'] === '1';
$payMethods = get_lookups('payment_method');
$cashPayMethods = array_values(array_filter($payMethods, fn($pm) => stripos($pm['item_label'], 'Due') === false));
$expCategories = get_lookups('expense_category');
$hospitals = db_fetch_all("SELECT id, hospital_code, hospital_name FROM hospitals WHERE is_deleted = 0 ORDER BY hospital_name ASC");
$patients = db_fetch_all("SELECT id, patient_code, full_name FROM patients WHERE is_deleted = 0 ORDER BY id DESC LIMIT 150");
$components = db_fetch_all("SELECT id, name, default_price FROM blood_components WHERE is_deleted = 0 ORDER BY id ASC");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_invoice') {
        require_perm('finance.create');
        $hospId = (int)($_POST['hospital_id'] ?? 0);
        $patId = (int)($_POST['patient_id'] ?? 0) ?: null;
        $desc = trim((string)($_POST['item_description'] ?? 'Blood Processing & Service'));
        $qty = max(1, (float)($_POST['quantity'] ?? 1));
        $unitPrice = max(0, (float)($_POST['unit_price'] ?? 0));
        $discount = max(0, (float)($_POST['discount_amount'] ?? 0));
        $taxPct = max(0, (float)($_POST['tax_pct'] ?? setting('tax_percentage', 0)));
        $notes = trim((string)($_POST['notes'] ?? ''));

        if ($hospId <= 0 || $unitPrice <= 0) {
            set_flash('danger', 'Select a hospital and enter a valid unit price.');
            redirect('pages/finance.php?tab=invoices');
        }

        db_begin();
        try {
            $invNo = next_document_number('invoice');
            $sub = round($qty * $unitPrice, 2);
            $afterDisc = max(0, $sub - $discount);
            $taxAmt = round($afterDisc * ($taxPct / 100), 2);
            $total = round($afterDisc + $taxAmt, 2);

            $invId = db_insert(
                "INSERT INTO invoices (invoice_number, invoice_date, hospital_id, patient_id, subtotal, discount_amount, tax_amount, total_amount, paid_amount, balance_amount, status, notes, created_by)
                 VALUES (?, CURDATE(), ?, ?, ?, ?, ?, ?, 0.00, ?, 'Unpaid', ?, ?)",
                [$invNo, $hospId, $patId, $sub, $discount, $taxAmt, $total, $total, $notes, (int)current_user()['id']]
            );
            db_insert(
                "INSERT INTO invoice_items (invoice_id, item_type, description, quantity, unit_price, line_total) VALUES (?, 'Service / Component', ?, ?, ?, ?)",
                [$invId, $desc, $qty, $unitPrice, $sub]
            );
            audit_log('INVOICE_CREATED', 'finance', $invId, $invNo, null, ['total' => $total]);
            db_commit();
            set_flash('success', "Invoice {$invNo} generated (" . format_money($total) . ").");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Failed to create invoice.');
        }
        redirect('pages/finance.php?tab=invoices');
    } elseif ($action === 'record_payment') {
        require_perm('finance.create');
        $invId = (int)($_POST['invoice_id'] ?? 0) ?: null;
        $hospId = (int)($_POST['hospital_id'] ?? 0);
        $method = trim((string)($_POST['payment_method'] ?? 'Cash'));
        $payType = in_array($_POST['payment_type'] ?? '', ['Invoice Payment', 'Advance', 'Refund'], true) ? $_POST['payment_type'] : 'Invoice Payment';
        $amount = max(0.01, (float)($_POST['amount'] ?? 0));
        $refNo = trim((string)($_POST['reference_no'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));
        $subToken = $_POST['sub_token'] ?? '';

        if (!consume_submission_token('rec_pay', $subToken)) {
            set_flash('warning', 'Duplicate payment prevented.');
            redirect('pages/finance.php?tab=payments');
        }
        if ($payType === 'Refund' && !has_perm('finance.approve')) {
            set_flash('danger', 'Refunds require Finance approval permission.');
            redirect('pages/finance.php?tab=payments');
        }

        db_begin();
        try {
            if ($invId) {
                $inv = db_fetch_one("SELECT * FROM invoices WHERE id = ? AND is_deleted = 0 FOR UPDATE", [$invId], 'i');
                if (!$inv) throw new RuntimeException('Invoice not found.');
                $hospId = (int)$inv['hospital_id'];
            }
            if ($hospId <= 0) throw new RuntimeException('Hospital is required.');

            $rcptNo = next_document_number('receipt');
            $isRefund = ($payType === 'Refund') ? 1 : 0;
            $uid = (int)current_user()['id'];

            $payId = db_insert(
                "INSERT INTO payments (receipt_number, invoice_id, hospital_id, payment_date, payment_method, amount, payment_type, reference_no, notes, received_by, approved_by, is_refund, status)
                 VALUES (?, ?, ?, CURDATE(), ?, ?, ?, ?, ?, ?, ?, ?, 'Completed')",
                [$rcptNo, $invId, $hospId, $method, $amount, $payType, $refNo, $notes, $uid, ($isRefund ? $uid : null), $isRefund]
            );

            if ($invId && !$isRefund) {
                $newPaid = round((float)$inv['paid_amount'] + $amount, 2);
                $newBal = max(0.00, round((float)$inv['total_amount'] - $newPaid, 2));
                $newStatus = $newBal <= 0 ? 'Paid' : 'Partially Paid';
                db_exec("UPDATE invoices SET paid_amount=?, balance_amount=?, status=? WHERE id=?", [$newPaid, $newBal, $newStatus, $invId], 'ddsi');
            } elseif ($invId && $isRefund) {
                $newPaid = max(0.00, round((float)$inv['paid_amount'] - $amount, 2));
                $newBal = max(0.00, round((float)$inv['total_amount'] - $newPaid, 2));
                $newStatus = $newPaid <= 0 ? 'Unpaid' : 'Partially Paid';
                db_exec("UPDATE invoices SET paid_amount=?, balance_amount=?, status=? WHERE id=?", [$newPaid, $newBal, $newStatus, $invId], 'ddsi');
            }

            audit_log('PAYMENT_RECORDED', 'finance', $payId, $rcptNo, null, ['type' => $payType, 'amount' => $amount]);
            db_commit();
            set_flash('success', "Receipt {$rcptNo} recorded (" . format_money($amount) . ").");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/finance.php?tab=payments');
    } elseif ($action === 'create_expense') {
        require_perm('finance.create');
        $expDate = $_POST['expense_date'] ?? date('Y-m-d');
        $cat = trim((string)($_POST['category'] ?? 'Other'));
        $amt = max(0.01, (float)($_POST['amount'] ?? 0));
        $method = trim((string)($_POST['payment_method'] ?? 'Cash'));
        $vendor = trim((string)($_POST['vendor_name'] ?? ''));
        $refNo = trim((string)($_POST['reference_no'] ?? ''));
        $desc = trim((string)($_POST['description'] ?? ''));

        if ($desc === '') {
            set_flash('danger', 'Expense description is required.');
            redirect('pages/finance.php?tab=expenses');
        }
        db_begin();
        try {
            $expCode = next_document_number('expense');
            $uid = (int)current_user()['id'];
            $autoApp = has_perm('finance.approve');
            $eid = db_insert(
                "INSERT INTO expenses (expense_code, expense_date, category, amount, payment_method, vendor_name, reference_no, description, created_by, approved_by, approved_at, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$expCode, $expDate, $cat, $amt, $method, $vendor, $refNo, $desc, $uid, ($autoApp ? $uid : null), ($autoApp ? date('Y-m-d H:i:s') : null), ($autoApp ? 'Approved' : 'Pending Approval')]
            );
            audit_log('EXPENSE_RECORDED', 'finance', $eid, $expCode, null, ['category' => $cat, 'amount' => $amt]);
            db_commit();
            set_flash('success', "Expense {$expCode} recorded.");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Failed to record expense.');
        }
        redirect('pages/finance.php?tab=expenses');
    } elseif ($action === 'approve_expense') {
        require_perm('finance.approve');
        $eid = (int)($_POST['expense_id'] ?? 0);
        db_exec("UPDATE expenses SET status='Approved', approved_by=?, approved_at=NOW() WHERE id=? AND is_deleted=0", [(int)current_user()['id'], $eid], 'ii');
        audit_log('EXPENSE_APPROVED', 'finance', $eid);
        set_flash('success', 'Expense approved.');
        redirect('pages/finance.php?tab=expenses');
    }
}

// Printable Invoice View
if (isset($_GET['print_invoice'])) {
    $invId = (int)$_GET['print_invoice'];
    $inv = db_fetch_one(
        "SELECT i.*, h.hospital_name, h.address, h.city, h.contact_phone, p.patient_code, p.full_name AS patient_name
         FROM invoices i INNER JOIN hospitals h ON h.id = i.hospital_id LEFT JOIN patients p ON p.id = i.patient_id
         WHERE i.id = ? AND i.is_deleted = 0",
        [$invId], 'i'
    );
    if (!$inv) { redirect('pages/finance.php'); }
    $items = db_fetch_all("SELECT * FROM invoice_items WHERE invoice_id = ?", [$invId], 'i');
    $page_title = 'Invoice: ' . $inv['invoice_number'];
    $breadcrumbs = [['label' => 'Finance', 'url' => url('pages/finance.php')], ['label' => $inv['invoice_number']]];
    $page_actions = '<button onclick="window.print()" class="btn btn-sm btn-blood"><i class="bi bi-printer me-1"></i>Print Invoice</button>';
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="bbms-card p-4 mx-auto" style="max-width: 780px;">
        <div class="d-flex justify-content-between border-bottom pb-3 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-0"><?= e(setting('blood_bank_name')) ?></h2>
                <div class="small text-muted"><?= e(setting('blood_bank_address')) ?> &bull; <?= e(setting('blood_bank_phone')) ?></div>
            </div>
            <div class="text-end">
                <div class="fw-bold fs-5">INVOICE</div>
                <div class="small"><code><?= e($inv['invoice_number']) ?></code> &bull; <?= format_date($inv['invoice_date']) ?></div>
                <?= status_badge($inv['status']) ?>
            </div>
        </div>
        <div class="small mb-3">
            <strong>Bill To:</strong> <?= e($inv['hospital_name']) ?> (<?= e($inv['city']) ?>) &bull; <?= e($inv['contact_phone']) ?>
            <?php if ($inv['patient_name']): ?><br><strong>Patient:</strong> <?= e($inv['patient_name']) ?> (<?= e($inv['patient_code']) ?>)<?php endif; ?>
        </div>
        <table class="table table-bordered table-sm small mb-3">
            <thead><tr><th>Description</th><th>Qty</th><th>Unit Price</th><th>Line Total</th></tr></thead>
            <tbody>
            <?php foreach ($items as $it): ?>
                <tr><td><?= e($it['description']) ?></td><td><?= e($it['quantity']) ?></td><td><?= format_money($it['unit_price']) ?></td><td><?= format_money($it['line_total']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="row justify-content-end small">
            <div class="col-md-5">
                <div class="d-flex justify-content-between"><span>Subtotal:</span><strong><?= format_money($inv['subtotal']) ?></strong></div>
                <div class="d-flex justify-content-between"><span>Discount:</span><span>- <?= format_money($inv['discount_amount']) ?></span></div>
                <div class="d-flex justify-content-between"><span>Tax:</span><span><?= format_money($inv['tax_amount']) ?></span></div>
                <div class="d-flex justify-content-between border-top pt-1 mt-1 fs-6"><strong>Total:</strong><strong><?= format_money($inv['total_amount']) ?></strong></div>
                <div class="d-flex justify-content-between text-success"><span>Paid:</span><span><?= format_money($inv['paid_amount']) ?></span></div>
                <div class="d-flex justify-content-between text-danger fw-bold"><span>Balance Due:</span><span><?= format_money($inv['balance_amount']) ?></span></div>
            </div>
        </div>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

$finKpi = [
    'billed' => (float)db_fetch_val("SELECT COALESCE(SUM(total_amount),0) FROM invoices WHERE is_deleted=0 AND status!='Voided'"),
    'receivable' => (float)db_fetch_val("SELECT COALESCE(SUM(balance_amount),0) FROM invoices WHERE is_deleted=0 AND status NOT IN ('Voided','Paid')"),
    'collected' => (float)db_fetch_val("SELECT COALESCE(SUM(IF(is_refund=1,-amount,amount)),0) FROM payments WHERE status='Completed'"),
    'expenses' => (float)db_fetch_val("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE is_deleted=0 AND status='Approved'"),
];

$invWhere = $dueOnly ? "i.is_deleted = 0 AND i.balance_amount > 0 AND i.status != 'Voided'" : "i.is_deleted = 0";
$expWhere = $dueOnly ? "e.is_deleted = 0 AND e.payment_method LIKE '%Due%' AND e.status != 'Voided'" : "e.is_deleted = 0";
$invoices = db_fetch_all("SELECT i.*, h.hospital_name, p.full_name AS patient_name FROM invoices i INNER JOIN hospitals h ON h.id = i.hospital_id LEFT JOIN patients p ON p.id = i.patient_id WHERE {$invWhere} ORDER BY i.id DESC LIMIT 50");
$unpaidInvoices = db_fetch_all("SELECT i.id, i.invoice_number, i.balance_amount, h.hospital_name FROM invoices i INNER JOIN hospitals h ON h.id = i.hospital_id WHERE i.is_deleted = 0 AND i.balance_amount > 0 AND i.status != 'Voided' ORDER BY i.id DESC");
$payments = db_fetch_all("SELECT py.*, h.hospital_name, i.invoice_number FROM payments py INNER JOIN hospitals h ON h.id = py.hospital_id LEFT JOIN invoices i ON i.id = py.invoice_id ORDER BY py.id DESC LIMIT 50");
$expenses = db_fetch_all("SELECT e.*, u.full_name AS creator_name FROM expenses e LEFT JOIN users u ON u.id = e.created_by WHERE {$expWhere} ORDER BY e.id DESC LIMIT 50");

$page_title = 'Finance, Billing & Expenses';
$page_subtitle = 'Hospital invoicing, payment receipts, advances/refunds, and operational expenses';
$breadcrumbs = [['label' => 'Finance & Billing']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3 mb-3">
    <div class="col-6 col-md-3"><div class="bbms-stat-card"><div class="text-muted small">Total Billed</div><div class="fs-5 fw-bold"><?= format_money($finKpi['billed']) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card"><div class="text-muted small">Total Collected</div><div class="fs-5 fw-bold text-success"><?= format_money($finKpi['collected']) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card"><div class="text-muted small">Receivables Due</div><div class="fs-5 fw-bold text-danger"><?= format_money($finKpi['receivable']) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card"><div class="text-muted small">Approved Expenses</div><div class="fs-5 fw-bold text-warning"><?= format_money($finKpi['expenses']) ?></div></div></div>
</div>

<ul class="nav nav-tabs mb-3">
    <li class="nav-item"><a class="nav-link <?= $tab === 'invoices' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/finance.php?tab=invoices')) ?>">Invoices</a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'payments' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/finance.php?tab=payments')) ?>">Payments &amp; Receipts</a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'expenses' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/finance.php?tab=expenses')) ?>">Expenses</a></li>
</ul>

<?php if ($tab === 'invoices'): ?>
<div class="row g-3">
    <?php if (has_perm('finance.create')): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Create Manual Invoice</h2>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="action" value="create_invoice">
                <div class="mb-2"><label class="form-label small fw-semibold">Hospital *</label><select name="hospital_id" class="form-select form-select-sm" required><option value="">-- Select --</option><?php foreach ($hospitals as $h): ?><option value="<?= (int)$h['id'] ?>"><?= e($h['hospital_name']) ?></option><?php endforeach; ?></select></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Patient (Optional)</label><select name="patient_id" class="form-select form-select-sm"><option value="">-- None --</option><?php foreach ($patients as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['patient_code']) ?> — <?= e($p['full_name']) ?></option><?php endforeach; ?></select></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Item / Service Description *</label><input type="text" name="item_description" class="form-control form-control-sm" required value="Blood Processing &amp; Cross-Match Charges"></div>
                <div class="row g-2 mb-2">
                    <div class="col-4"><label class="form-label small fw-semibold">Qty</label><input type="number" step="1" name="quantity" class="form-control form-control-sm" value="1" min="1"></div>
                    <div class="col-4"><label class="form-label small fw-semibold">Unit Price</label><input type="number" step="0.01" name="unit_price" class="form-control form-control-sm" value="2500" required></div>
                    <div class="col-4"><label class="form-label small fw-semibold">Discount</label><input type="number" step="0.01" name="discount_amount" class="form-control form-control-sm" value="0"></div>
                </div>
                <div class="mb-3"><label class="form-label small fw-semibold">Notes</label><input type="text" name="notes" class="form-control form-control-sm"></div>
                <button type="submit" class="btn btn-sm btn-blood w-100">Generate Invoice</button>
            </form>
        </div>
    </div>
    <?php endif; ?>
    <div class="col-lg-<?= has_perm('finance.create') ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header">
                <span><?= $dueOnly ? 'Due / Unpaid Invoices' : 'Invoices' ?></span>
                <div class="d-flex gap-1">
                    <a href="<?= e(url('pages/finance.php?tab=invoices')) ?>" class="btn btn-sm <?= !$dueOnly ? 'btn-dark' : 'btn-outline-secondary' ?>">All</a>
                    <a href="<?= e(url('pages/finance.php?tab=invoices&due=1')) ?>" class="btn btn-sm <?= $dueOnly ? 'btn-danger' : 'btn-outline-danger' ?>">Due Only</a>
                </div>
            </div>
            <div class="table-responsive"><table class="table table-sm align-middle mb-0 small">
                <thead><tr><th>Invoice #</th><th>Hospital / Patient</th><th>Total</th><th>Paid</th><th>Balance</th><th>Status</th><th>Print</th></tr></thead>
                <tbody>
                <?php if (empty($invoices)): ?><tr><td colspan="7" class="text-center text-muted py-4">No invoices yet.</td></tr>
                <?php else: foreach ($invoices as $inv): ?>
                    <tr>
                        <td><code><?= e($inv['invoice_number']) ?></code><div class="text-muted"><?= format_date($inv['invoice_date']) ?></div></td>
                        <td><strong><?= e($inv['hospital_name']) ?></strong><div class="text-muted"><?= e($inv['patient_name'] ?: '') ?></div></td>
                        <td><?= format_money($inv['total_amount']) ?></td>
                        <td class="text-success"><?= format_money($inv['paid_amount']) ?></td>
                        <td class="fw-bold <?= (float)$inv['balance_amount'] > 0 ? 'text-primary' : 'text-muted' ?>">
                            <?= format_money($inv['balance_amount']) ?>
                            <?php if ((float)$inv['balance_amount'] > 0): ?>
                                <div><span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size:0.65rem;">Receivable (لینے ہیں)</span></div>
                            <?php endif; ?>
                        </td>
                        <td><?= status_badge($inv['status']) ?></td>
                        <td><a href="<?= e(url('pages/finance.php?print_invoice=' . $inv['id'])) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer"></i></a></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table></div>
        </div>
    </div>
</div>

<?php elseif ($tab === 'payments'): ?>
<div class="row g-3">
    <?php if (has_perm('finance.create')): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Record Payment / Advance / Refund</h2>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="action" value="record_payment"><input type="hidden" name="sub_token" value="<?= e(issue_submission_token('rec_pay')) ?>">
                <div class="mb-2"><label class="form-label small fw-semibold">Type</label><select name="payment_type" class="form-select form-select-sm"><option value="Invoice Payment">Invoice Payment</option><option value="Advance">Advance</option><?php if (has_perm('finance.approve')): ?><option value="Refund">Refund (Requires Approval)</option><?php endif; ?></select></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Unpaid Invoice (Optional for Advance)</label><select name="invoice_id" class="form-select form-select-sm"><option value="">-- Select Invoice --</option><?php foreach ($unpaidInvoices as $ui): ?><option value="<?= (int)$ui['id'] ?>"><?= e($ui['invoice_number']) ?> — <?= e($ui['hospital_name']) ?> (Due: <?= format_money($ui['balance_amount']) ?>)</option><?php endforeach; ?></select></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Hospital (If Advance)</label><select name="hospital_id" class="form-select form-select-sm"><option value="">-- Auto from Invoice --</option><?php foreach ($hospitals as $h): ?><option value="<?= (int)$h['id'] ?>"><?= e($h['hospital_name']) ?></option><?php endforeach; ?></select></div>
                <div class="row g-2 mb-2">
                    <div class="col-6"><label class="form-label small fw-semibold">Method</label><select name="payment_method" class="form-select form-select-sm"><?php foreach ($cashPayMethods as $pm): ?><option value="<?= e($pm['item_label']) ?>"><?= e($pm['item_label']) ?></option><?php endforeach; ?></select></div>
                    <div class="col-6"><label class="form-label small fw-semibold">Amount *</label><input type="number" step="0.01" name="amount" class="form-control form-control-sm" required></div>
                </div>
                <div class="mb-3"><label class="form-label small fw-semibold">Reference # / Notes</label><input type="text" name="reference_no" class="form-control form-control-sm" placeholder="Cheque / IBFT ref"></div>
                <button type="submit" class="btn btn-sm btn-blood w-100">Post Receipt</button>
            </form>
        </div>
    </div>
    <?php endif; ?>
    <div class="col-lg-<?= has_perm('finance.create') ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header"><span>Receipts &amp; Payments Ledger</span></div>
            <div class="table-responsive"><table class="table table-sm align-middle mb-0 small">
                <thead><tr><th>Receipt #</th><th>Date</th><th>Hospital</th><th>Invoice</th><th>Method / Type</th><th>Amount</th></tr></thead>
                <tbody>
                <?php if (empty($payments)): ?><tr><td colspan="6" class="text-center text-muted py-4">No payments recorded.</td></tr>
                <?php else: foreach ($payments as $py): ?>
                    <tr>
                        <td><code><?= e($py['receipt_number']) ?></code></td>
                        <td><?= format_date($py['payment_date']) ?></td>
                        <td><?= e($py['hospital_name']) ?></td>
                        <td><?= e($py['invoice_number'] ?: 'Advance') ?></td>
                        <td><?= e($py['payment_method']) ?> &bull; <?= e($py['payment_type']) ?></td>
                        <td class="fw-bold <?= $py['is_refund'] ? 'text-danger' : 'text-success' ?>"><?= $py['is_refund'] ? '-' : '' ?><?= format_money($py['amount']) ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table></div>
        </div>
    </div>
</div>

<?php elseif ($tab === 'expenses'): ?>
<div class="row g-3">
    <?php if (has_perm('finance.create')): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Record Blood Bank Expense</h2>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="action" value="create_expense">
                <div class="row g-2 mb-2">
                    <div class="col-6"><label class="form-label small fw-semibold">Date *</label><input type="date" name="expense_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required></div>
                    <div class="col-6"><label class="form-label small fw-semibold">Category *</label><select name="category" class="form-select form-select-sm"><?php foreach ($expCategories as $ec): ?><option value="<?= e($ec['item_label']) ?>"><?= e($ec['item_label']) ?></option><?php endforeach; ?></select></div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6"><label class="form-label small fw-semibold">Amount *</label><input type="number" step="0.01" name="amount" class="form-control form-control-sm" required></div>
                    <div class="col-6"><label class="form-label small fw-semibold">Paid Through</label><select name="payment_method" class="form-select form-select-sm"><?php foreach ($payMethods as $pm): $pmL = $pm['item_label']; $pmT = strcasecmp($pmL, 'Due') === 0 ? 'Due — Payable (رقم دینی ہے)' : $pmL; ?><option value="<?= e($pmL) ?>"><?= e($pmT) ?></option><?php endforeach; ?></select></div>
                </div>
                <div class="mb-2"><label class="form-label small fw-semibold">Vendor / Payee</label><input type="text" name="vendor_name" class="form-control form-control-sm"></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Reference #</label><input type="text" name="reference_no" class="form-control form-control-sm"></div>
                <div class="mb-3"><label class="form-label small fw-semibold">Description *</label><textarea name="description" class="form-control form-control-sm" rows="2" required></textarea></div>
                <button type="submit" class="btn btn-sm btn-blood w-100">Save Expense</button>
            </form>
        </div>
    </div>
    <?php endif; ?>
    <div class="col-lg-<?= has_perm('finance.create') ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header">
                <span><?= $dueOnly ? 'Due Expenses' : 'Expenses Register' ?></span>
                <div class="d-flex gap-1">
                    <a href="<?= e(url('pages/finance.php?tab=expenses')) ?>" class="btn btn-sm <?= !$dueOnly ? 'btn-dark' : 'btn-outline-secondary' ?>">All</a>
                    <a href="<?= e(url('pages/finance.php?tab=expenses&due=1')) ?>" class="btn btn-sm <?= $dueOnly ? 'btn-danger' : 'btn-outline-danger' ?>">Due Only</a>
                </div>
            </div>
            <div class="table-responsive"><table class="table table-sm align-middle mb-0 small">
                <thead><tr><th>Code</th><th>Date</th><th>Category</th><th>Vendor &amp; Description</th><th>Amount</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                <?php if (empty($expenses)): ?><tr><td colspan="7" class="text-center text-muted py-4">No expenses recorded.</td></tr>
                <?php else: foreach ($expenses as $ex): ?>
                    <tr>
                        <td><code><?= e($ex['expense_code']) ?></code></td>
                        <td><?= format_date($ex['expense_date']) ?></td>
                        <td><?= e($ex['category']) ?></td>
                        <td><strong><?= e($ex['vendor_name'] ?: '—') ?></strong><div class="text-muted"><?= e($ex['description']) ?></div></td>
                        <td class="fw-bold"><?= format_money($ex['amount']) ?></td>
                        <td>
                            <?= status_badge($ex['status']) ?>
                            <?php if (stripos((string)($ex['payment_method'] ?? ''), 'Due') !== false): ?>
                                <div class="mt-1"><span class="badge bg-danger-subtle text-danger border border-danger-subtle" style="font-size:0.65rem;">Payable Due (دینے ہیں)</span></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($ex['status'] === 'Pending Approval' && has_perm('finance.approve')): ?>
                            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="approve_expense"><input type="hidden" name="expense_id" value="<?= (int)$ex['id'] ?>"><button class="btn btn-sm btn-success">Approve</button></form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table></div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
