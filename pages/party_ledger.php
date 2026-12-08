<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('reports.view');

bbms_simple_defaults_ensure();

$mode = in_array($_GET['mode'] ?? 'buyer', ['buyer', 'hospital', 'supplier'], true) ? $_GET['mode'] : 'buyer';
$selectedKey = trim((string)($_GET['key'] ?? ''));
$searchQ = trim((string)($_GET['q'] ?? ''));
$dueOnly = !isset($_GET['show']) || $_GET['show'] !== 'all';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $uid = (int)current_user()['id'];

    if ($action === 'collect_khata_lumpsum') {
        require_any_perm(['finance.create', 'issues.issue']);
        $postMode = in_array($_POST['mode'] ?? 'buyer', ['buyer', 'hospital'], true) ? $_POST['mode'] : 'buyer';
        $postKey = trim((string)($_POST['party_key'] ?? ''));
        $payAmt = (float)($_POST['pay_amount'] ?? 0);
        $payMethod = trim((string)($_POST['payment_method'] ?? 'Cash'));
        $payDate = trim((string)($_POST['payment_date'] ?? date('d/m/Y')));
        $refNo = trim((string)($_POST['reference_no'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));
        $returnTo = trim((string)($_POST['return_to'] ?? ''));

        try {
            $res = bbms_collect_khata_lumpsum($postMode, $postKey, $payAmt, $payMethod, $payDate, $refNo, $notes, $uid);
            set_flash(
                'success',
                "Received " . format_money($res['applied']) . " from {$res['party_name']} via {$payMethod} across {$res['settled_invoices']} bill(s). Remaining Khata Due: " . format_money($res['remaining_due'])
            );
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        if ($returnTo === 'due') {
            redirect('pages/simple_reports.php?tab=due');
        }
        redirect('pages/party_ledger.php?mode=' . urlencode($postMode) . '&key=' . urlencode($postKey));
    } elseif ($action === 'settle_supplier_expense') {
        require_any_perm(['finance.approve', 'inventory.create']);
        $expId = (int)($_POST['expense_id'] ?? 0);
        $vendorKey = trim((string)($_POST['party_key'] ?? ''));
        $payMethod = trim((string)($_POST['payment_method'] ?? 'Cash'));
        if (stripos($payMethod, 'Due') !== false) {
            $payMethod = 'Cash';
        }
        if ($expId > 0) {
            $exp = db_fetch_one("SELECT * FROM expenses WHERE id = ? AND is_deleted = 0", [$expId], 'i');
            if ($exp) {
                db_exec(
                    "UPDATE expenses SET payment_method = ?, status = 'Approved', approved_by = ?, approved_at = NOW(), description = CONCAT(description, ?) WHERE id = ?",
                    [$payMethod, $uid, " [Settled via {$payMethod} on " . date('d/m/Y') . "]", $expId],
                    'sisi'
                );
                audit_log('DUE_PURCHASE_SETTLED', 'finance', $expId, $exp['expense_code'], null, ['method' => $payMethod]);
                set_flash('success', "Payable {$exp['expense_code']} marked Paid via {$payMethod}.");
            }
        } elseif ($vendorKey !== '') {
            $openRows = db_fetch_all(
                "SELECT * FROM expenses WHERE is_deleted = 0 AND payment_method LIKE '%Due%' AND status != 'Voided' AND LOWER(TRIM(COALESCE(vendor_name,''))) = LOWER(?)",
                [$vendorKey]
            );
            $cnt = 0;
            $tot = 0.0;
            foreach ($openRows as $er) {
                db_exec(
                    "UPDATE expenses SET payment_method = ?, status = 'Approved', approved_by = ?, approved_at = NOW(), description = CONCAT(description, ?) WHERE id = ?",
                    [$payMethod, $uid, " [Bulk Settled via {$payMethod} on " . date('d/m/Y') . "]", (int)$er['id']],
                    'sisi'
                );
                $cnt++;
                $tot += (float)$er['amount'];
            }
            if ($cnt > 0) {
                audit_log('SUPPLIER_KHATA_SETTLED', 'finance', 0, $vendorKey, null, ['count' => $cnt, 'amount' => $tot, 'method' => $payMethod]);
                set_flash('success', "Settled {$cnt} due bill(s) totaling " . format_money($tot) . " for {$vendorKey} via {$payMethod}.");
            }
        }
        redirect('pages/party_ledger.php?mode=supplier&key=' . urlencode($vendorKey));
    } elseif ($action === 'quick_add_hospital') {
        require_any_perm(['issues.issue', 'hospitals.create', 'finance.create']);
        try {
            $hosp = bbms_create_or_update_quick_hospital(
                (string)($_POST['hospital_name'] ?? ''),
                (string)($_POST['contact_phone'] ?? ''),
                $uid
            );
            $verb = !empty($hosp['_created']) ? 'registered' : 'updated';
            set_flash('success', "Hospital / Regular Party '{$hosp['hospital_name']}' ({$hosp['hospital_code']}) {$verb}.");
            redirect('pages/party_ledger.php?mode=hospital&show=all&key=' . (int)$hosp['id']);
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/party_ledger.php?mode=hospital&show=all');
        }
    }
}

$cashMethods = array_values(array_filter(get_lookups('payment_method'), fn($pm) => stripos($pm['item_label'], 'Due') === false));

// Load Khatas for current mode
$buyerKhatas = bbms_get_receivable_khatas('buyer', false);
$hospitalKhatas = bbms_get_receivable_khatas('hospital', false);

// Build Supplier Payable Khatas
$allPurchaseExpenses = db_fetch_all(
    "SELECT * FROM expenses WHERE is_deleted = 0 AND status != 'Voided' AND (category = 'Blood Stock Purchase' OR payment_method LIKE '%Due%') ORDER BY expense_date DESC, id DESC"
);
$supplierGroups = [];
foreach ($allPurchaseExpenses as $ex) {
    $vName = trim((string)($ex['vendor_name'] ?: 'General Supplier'));
    $vKey = strtolower($vName);
    if (!isset($supplierGroups[$vKey])) {
        $supplierGroups[$vKey] = [
            'key' => $vName,
            'name' => $vName,
            'bill_count' => 0,
            'due_count' => 0,
            'total_amount' => 0.0,
            'paid_amount' => 0.0,
            'due_amount' => 0.0,
            'last_date' => $ex['expense_date'],
            'expenses' => [],
        ];
    }
    $sg = &$supplierGroups[$vKey];
    $isDue = stripos((string)$ex['payment_method'], 'Due') !== false;
    $amt = (float)$ex['amount'];
    $sg['bill_count']++;
    $sg['total_amount'] += $amt;
    if ($isDue) {
        $sg['due_count']++;
        $sg['due_amount'] += $amt;
    } else {
        $sg['paid_amount'] += $amt;
    }
    if ($ex['expense_date'] > $sg['last_date']) {
        $sg['last_date'] = $ex['expense_date'];
    }
    $sg['expenses'][] = $ex;
    unset($sg);
}
$supplierKhatas = array_values($supplierGroups);
usort($supplierKhatas, fn($a, $b) => ($b['due_amount'] <=> $a['due_amount']) ?: strcmp($b['last_date'], $a['last_date']));

// Totals for KPI strip
$totalReceivableAll = array_sum(array_column($buyerKhatas, 'balance_amount'));
$dueBuyerCount = count(array_filter($buyerKhatas, fn($k) => $k['balance_amount'] > 0.009));
$totalPayableAll = array_sum(array_column($supplierKhatas, 'due_amount'));

// Selected Party Detail
$selectedKhata = null;
$selectedSupplier = null;
$ledgerTimeline = [];

if ($selectedKey !== '') {
    if ($mode === 'buyer') {
        foreach ($buyerKhatas as $k) {
            if ($k['key'] === $selectedKey) {
                $selectedKhata = $k;
                break;
            }
        }
    } elseif ($mode === 'hospital') {
        foreach ($hospitalKhatas as $k) {
            if ($k['key'] === $selectedKey) {
                $selectedKhata = $k;
                break;
            }
        }
    } elseif ($mode === 'supplier') {
        foreach ($supplierKhatas as $sk) {
            if (strcasecmp($sk['key'], $selectedKey) === 0) {
                $selectedSupplier = $sk;
                break;
            }
        }
    }
}

if ($selectedKhata !== null) {
    $invIds = array_map(fn($i) => (int)$i['invoice_id'], $selectedKhata['invoices']);
    $payRows = [];
    if (!empty($invIds)) {
        $ph = implode(',', array_fill(0, count($invIds), '?'));
        $payRows = db_fetch_all(
            "SELECT p.*, inv.invoice_number
             FROM payments p
             INNER JOIN invoices inv ON inv.id = p.invoice_id
             WHERE p.invoice_id IN ({$ph}) AND p.status = 'Completed'
             ORDER BY p.payment_date ASC, p.id ASC",
            $invIds
        );
    }
    foreach ($selectedKhata['invoices'] as $inv) {
        $ledgerTimeline[] = [
            'sort_date' => $inv['invoice_date'],
            'sort_type' => 1,
            'sort_id' => (int)$inv['invoice_id'],
            'date' => $inv['invoice_date'],
            'ref' => $inv['invoice_number'],
            'voucher' => $inv['voucher_number'] ?? '',
            'issue_id' => (int)($inv['issue_id'] ?? 0),
            'particulars' => ($mode === 'hospital' && !empty($inv['patient_name']) ? $inv['patient_name'] . ' — ' : '')
                . (bbms_format_bags_list($inv['bags_list'] ?? '') ?: 'Blood Issue / Bill'),
            'debit' => (float)$inv['total_amount'],
            'credit' => 0.0,
            'status' => $inv['status'],
        ];
    }
    foreach ($payRows as $pr) {
        $isRef = !empty($pr['is_refund']);
        $ledgerTimeline[] = [
            'sort_date' => $pr['payment_date'],
            'sort_type' => 2,
            'sort_id' => (int)$pr['id'],
            'date' => $pr['payment_date'],
            'ref' => $pr['receipt_number'],
            'voucher' => $pr['invoice_number'],
            'issue_id' => 0,
            'particulars' => "Payment ({$pr['payment_method']})" . ($pr['reference_no'] ? " [Ref: {$pr['reference_no']}]" : '') . ($pr['notes'] ? " — {$pr['notes']}" : ''),
            'debit' => $isRef ? (float)$pr['amount'] : 0.0,
            'credit' => $isRef ? 0.0 : (float)$pr['amount'],
            'status' => 'Received',
        ];
    }
    usort($ledgerTimeline, function ($a, $b) {
        return strcmp($a['sort_date'], $b['sort_date'])
            ?: ($a['sort_type'] <=> $b['sort_type'])
            ?: ($a['sort_id'] <=> $b['sort_id']);
    });
}

$page_title = 'Party Khata / Running Account Ledger';
$page_subtitle = 'پارٹی کھاتہ اور اکٹھی وصولی — Track multiple bills per regular party/hospital & accept lump-sum payments';
$breadcrumbs = [['label' => 'Due Payments', 'url' => url('pages/simple_reports.php?tab=due')], ['label' => 'Party Khata']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-2 mb-3 bbms-no-print">
    <div class="col-md-4">
        <div class="bbms-stat-card py-2 px-3 border-start border-4 border-primary">
            <div class="small fw-bold text-primary"><i class="bi bi-arrow-down-left-circle me-1"></i>TOTAL RECEIVABLE KHATA (لینے ہیں)</div>
            <div class="fs-4 fw-bold text-primary"><?= format_money($totalReceivableAll) ?> <span class="fs-6 text-muted fw-normal">(<?= $dueBuyerCount ?> parties)</span></div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="bbms-stat-card py-2 px-3 border-start border-4 border-danger">
            <div class="small fw-bold text-danger"><i class="bi bi-arrow-up-right-circle me-1"></i>TOTAL SUPPLIER PAYABLE (دینے ہیں)</div>
            <div class="fs-4 fw-bold text-danger"><?= format_money($totalPayableAll) ?></div>
        </div>
    </div>
    <div class="col-md-4 d-flex align-items-center justify-content-end gap-2">
        <a href="<?= e(url('pages/quick_issue.php')) ?>" class="btn btn-sm btn-blood"><i class="bi bi-truck me-1"></i>Issue / Sell Blood</a>
        <a href="<?= e(url('pages/simple_reports.php?tab=due')) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-exclamation-circle me-1"></i>Due List</a>
    </div>
</div>

<?php if ($selectedKhata !== null): ?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 bbms-no-print">
    <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode))) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>All Parties Khata</a>
    <div class="d-flex gap-2">
        <?php if ($mode === 'hospital'): ?>
        <a href="<?= e(url('pages/quick_issue.php?mode=existing&party=' . urlencode('H:' . (int)$selectedKhata['hospital_id']))) ?>" class="btn btn-sm btn-blood"><i class="bi bi-truck me-1"></i>Issue / Sell Blood to Hospital</a>
        <?php endif; ?>
        <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer me-1"></i>Print Khata Statement</button>
    </div>
</div>

<div class="bbms-card p-3 mb-3 border border-primary-subtle">
    <div class="row g-3 align-items-center">
        <div class="col-lg-6">
            <div class="text-uppercase small fw-bold text-primary mb-1"><?= $mode === 'hospital' ? 'Hospital / Party Account Khata (ہسپتال کھاتہ)' : 'Buyer / Party Khata (خریدار کھاتہ)' ?></div>
            <h2 class="h4 fw-bold mb-1"><?= e($selectedKhata['name']) ?></h2>
            <div class="small text-muted">
                <?php if (!empty($selectedKhata['codes'])): ?>
                    <span class="me-2">Code(s): <code><?= e(implode(', ', $selectedKhata['codes'])) ?></code></span>
                <?php endif; ?>
                <?php if ($selectedKhata['phone'] !== ''): ?>
                    <span class="me-2"><i class="bi bi-telephone"></i> <?= e($selectedKhata['phone']) ?></span>
                <?php endif; ?>
                <?php if ($mode === 'buyer' && $selectedKhata['hospital_name'] !== ''): ?>
                    <span><i class="bi bi-hospital"></i> <?= e($selectedKhata['hospital_name']) ?></span>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="row g-2 text-center">
                <div class="col-4">
                    <div class="p-2 rounded bg-light border">
                        <div class="text-muted" style="font-size:0.72rem;">Total Billed (کل بل)</div>
                        <div class="fw-bold"><?= format_money($selectedKhata['total_amount']) ?></div>
                    </div>
                </div>
                <div class="col-4">
                    <div class="p-2 rounded bg-success-subtle border border-success-subtle">
                        <div class="text-success" style="font-size:0.72rem;">Paid (وصول شدہ)</div>
                        <div class="fw-bold text-success"><?= format_money($selectedKhata['paid_amount']) ?></div>
                    </div>
                </div>
                <div class="col-4">
                    <div class="p-2 rounded bg-primary-subtle border border-primary-subtle">
                        <div class="text-primary fw-semibold" style="font-size:0.72rem;">Due Balance (بقایا)</div>
                        <div class="fw-bold text-primary"><?= format_money($selectedKhata['balance_amount']) ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($selectedKhata['balance_amount'] > 0.009 && has_any_perm(['finance.create', 'issues.issue'])): ?>
<div class="bbms-card p-3 mb-3 border border-primary bg-primary-subtle bg-opacity-10 bbms-no-print">
    <div class="fw-bold text-primary small mb-2"><i class="bi bi-cash-coin me-1"></i>Receive Lump-Sum Khata Payment (اکٹھی پیمنٹ وصول کریں — پرانے بل خودکار ایڈجسٹ ہوں گے)</div>
    <form method="post" class="row g-2 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="collect_khata_lumpsum">
        <input type="hidden" name="mode" value="<?= e($mode) ?>">
        <input type="hidden" name="party_key" value="<?= e($selectedKhata['key']) ?>">
        <div class="col-md-2">
            <label class="form-label small fw-semibold mb-1">Amount (PKR) *</label>
            <input type="number" step="0.01" min="0.01" max="<?= e(number_format($selectedKhata['balance_amount'], 2, '.', '')) ?>" name="pay_amount" class="form-control form-control-sm fw-bold" value="<?= e(number_format($selectedKhata['balance_amount'], 2, '.', '')) ?>" required>
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold mb-1">Method</label>
            <select name="payment_method" class="form-select form-select-sm">
                <?php foreach ($cashMethods as $cm): ?><option value="<?= e($cm['item_label']) ?>"><?= e($cm['item_label']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold mb-1">Date (DD/MM/YYYY)</label>
            <input type="text" name="payment_date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y')) ?>" required>
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold mb-1">Ref / Slip #</label>
            <input type="text" name="reference_no" class="form-control form-control-sm" placeholder="Optional">
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold mb-1">Note</label>
            <input type="text" name="notes" class="form-control form-control-sm" placeholder="Optional note">
        </div>
        <div class="col-md-2">
            <button type="submit" class="btn btn-sm btn-primary w-100 fw-semibold"><i class="bi bi-check2-circle me-1"></i>Receive Payment</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="bbms-card mb-3">
    <div class="bbms-card-header"><span><i class="bi bi-list-check me-2"></i>Running Khata Statement (بل اور وصولی کا مکمل کھاتہ)</span></div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
                <tr>
                    <th>Date</th>
                    <th>Ref / Receipt #</th>
                    <th>Particulars (تفصیل)</th>
                    <th class="text-end">Bill / Debit (+)</th>
                    <th class="text-end text-success">Paid / Credit (-)</th>
                    <th class="text-end text-primary">Running Balance (بقایا)</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $running = 0.0;
                foreach ($ledgerTimeline as $row):
                    $running = round($running + $row['debit'] - $row['credit'], 2);
                ?>
                <tr class="<?= $row['credit'] > 0 ? 'table-success bg-opacity-10' : '' ?>">
                    <td><?= e(format_date($row['date'])) ?></td>
                    <td>
                        <code><?= e($row['ref']) ?></code>
                        <?php if ($row['voucher'] !== '' && $row['issue_id'] > 0): ?>
                            <div class="d-flex gap-2 bbms-no-print" style="font-size:0.72rem;">
                                <a href="<?= e(url('pages/issue_bill.php?id=' . $row['issue_id'])) ?>" class="text-decoration-none"><i class="bi bi-receipt"></i> Bill</a>
                                <a href="<?= e(url('pages/issue_report.php?id=' . $row['issue_id'])) ?>" class="text-decoration-none text-danger"><?= e($row['voucher']) ?></a>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td><?= e($row['particulars']) ?></td>
                    <td class="text-end fw-semibold"><?= $row['debit'] > 0 ? format_money($row['debit']) : '—' ?></td>
                    <td class="text-end fw-semibold text-success"><?= $row['credit'] > 0 ? format_money($row['credit']) : '—' ?></td>
                    <td class="text-end fw-bold <?= $running > 0.009 ? 'text-primary' : 'text-success' ?>"><?= format_money($running) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($ledgerTimeline)): ?><tr><td colspan="6" class="text-center text-muted py-4">No transactions recorded yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="bbms-card">
    <div class="bbms-card-header"><span><i class="bi bi-receipt me-2"></i>All Bills / Invoices Summary (<?= count($selectedKhata['invoices']) ?>)</span></div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light"><tr><th>Date</th><th>Invoice / Voucher</th><th>Bags</th><th class="text-end">Total</th><th class="text-end">Paid</th><th class="text-end">Due</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($selectedKhata['invoices'] as $inv): ?>
                <tr>
                    <td><?= e(format_date($inv['invoice_date'])) ?></td>
                    <td><code><?= e($inv['invoice_number']) ?></code> <?= $inv['voucher_number'] ? '<span class="text-muted">(' . e($inv['voucher_number']) . ')</span>' : '' ?></td>
                    <td><?= e(bbms_format_bags_list($inv['bags_list'] ?? '')) ?></td>
                    <td class="text-end"><?= format_money($inv['total_amount']) ?></td>
                    <td class="text-end text-success"><?= format_money($inv['paid_amount']) ?></td>
                    <td class="text-end fw-bold <?= (float)$inv['balance_amount'] > 0 ? 'text-primary' : 'text-muted' ?>"><?= format_money($inv['balance_amount']) ?></td>
                    <td><?= status_badge($inv['status']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php elseif ($selectedSupplier !== null): ?>
<div class="d-flex justify-content-between align-items-center mb-3 bbms-no-print">
    <a href="<?= e(url('pages/party_ledger.php?mode=supplier')) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>All Suppliers Khata</a>
    <?php if ($selectedSupplier['due_amount'] > 0 && has_any_perm(['finance.approve', 'inventory.create'])): ?>
    <form method="post" class="d-flex gap-2 align-items-center">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="settle_supplier_expense">
        <input type="hidden" name="party_key" value="<?= e($selectedSupplier['key']) ?>">
        <select name="payment_method" class="form-select form-select-sm" style="width:140px;">
            <?php foreach ($cashMethods as $cm): ?><option value="<?= e($cm['item_label']) ?>"><?= e($cm['item_label']) ?></option><?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-sm btn-danger text-nowrap"><i class="bi bi-check2-all me-1"></i>Pay All Due (<?= format_money($selectedSupplier['due_amount']) ?>)</button>
    </form>
    <?php endif; ?>
</div>

<div class="bbms-card p-3 mb-3 border border-danger-subtle">
    <div class="row align-items-center">
        <div class="col-md-6">
            <div class="text-uppercase small fw-bold text-danger">Supplier Payable Khata (سپلائر کھاتہ — پیسے دینے ہیں)</div>
            <h2 class="h4 fw-bold mb-0"><?= e($selectedSupplier['name']) ?></h2>
        </div>
        <div class="col-md-6 text-md-end">
            <span class="me-3 small">Total Purchased: <strong><?= format_money($selectedSupplier['total_amount']) ?></strong></span>
            <span class="me-3 small text-success">Paid: <strong><?= format_money($selectedSupplier['paid_amount']) ?></strong></span>
            <span class="small text-danger fw-bold">Payable Due: <?= format_money($selectedSupplier['due_amount']) ?></span>
        </div>
    </div>
</div>

<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light"><tr><th>Code</th><th>Date</th><th>Description</th><th>Method</th><th class="text-end">Amount</th><th class="bbms-no-print">Action</th></tr></thead>
            <tbody>
                <?php foreach ($selectedSupplier['expenses'] as $ex): $isDue = stripos((string)$ex['payment_method'], 'Due') !== false; ?>
                <tr>
                    <td><code><?= e($ex['expense_code']) ?></code></td>
                    <td><?= e(format_date($ex['expense_date'])) ?></td>
                    <td><?= e($ex['description']) ?></td>
                    <td><span class="badge <?= $isDue ? 'bg-danger-subtle text-danger' : 'bg-success-subtle text-success' ?>"><?= e($ex['payment_method']) ?></span></td>
                    <td class="text-end fw-bold"><?= format_money($ex['amount']) ?></td>
                    <td class="bbms-no-print">
                        <?php if ($isDue && has_any_perm(['finance.approve', 'inventory.create'])): ?>
                        <form method="post" class="d-flex gap-1">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="settle_supplier_expense">
                            <input type="hidden" name="expense_id" value="<?= (int)$ex['id'] ?>">
                            <input type="hidden" name="party_key" value="<?= e($selectedSupplier['key']) ?>">
                            <select name="payment_method" class="form-select form-select-sm" style="width:105px;">
                                <?php foreach ($cashMethods as $cm): ?><option value="<?= e($cm['item_label']) ?>"><?= e($cm['item_label']) ?></option><?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-sm btn-danger">Mark Paid</button>
                        </form>
                        <?php else: ?>
                        <span class="text-muted">Settled</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php else: ?>
<ul class="nav nav-tabs mb-3 bbms-no-print">
    <li class="nav-item">
        <a class="nav-link <?= $mode === 'buyer' ? 'active fw-bold text-primary' : '' ?>" href="<?= e(url('pages/party_ledger.php?mode=buyer' . ($dueOnly ? '' : '&show=all'))) ?>">
            <i class="bi bi-person-lines-fill me-1"></i>Customer / Buyer Khata (<?= count($buyerKhatas) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $mode === 'hospital' ? 'active fw-bold text-primary' : '' ?>" href="<?= e(url('pages/party_ledger.php?mode=hospital' . ($dueOnly ? '' : '&show=all'))) ?>">
            <i class="bi bi-hospital me-1"></i>Hospital / Party Account Khata (<?= count($hospitalKhatas) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $mode === 'supplier' ? 'active fw-bold text-danger' : 'text-danger' ?>" href="<?= e(url('pages/party_ledger.php?mode=supplier' . ($dueOnly ? '' : '&show=all'))) ?>">
            <i class="bi bi-box-seam me-1"></i>Supplier Payable Khata (<?= count($supplierKhatas) ?>)
        </a>
    </li>
</ul>

<div class="bbms-card p-3 mb-3 bbms-no-print">
    <form method="get" class="row g-2 align-items-center">
        <input type="hidden" name="mode" value="<?= e($mode) ?>">
        <div class="col-md-5">
            <input type="text" name="q" class="form-control form-control-sm" value="<?= e($searchQ) ?>" placeholder="Search by Party Name, Phone, Hospital, or Code (e.g. PAT-...)...">
        </div>
        <div class="col-md-3">
            <select name="show" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="due" <?= $dueOnly ? 'selected' : '' ?>>With Due Balance Only (بقایا والے)</option>
                <option value="all" <?= !$dueOnly ? 'selected' : '' ?>>All Parties (تمام کھاتے)</option>
            </select>
        </div>
        <div class="col-md-4 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-blood"><i class="bi bi-search me-1"></i>Search</button>
            <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode))) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
        </div>
    </form>
</div>

<?php if ($mode === 'hospital'): ?>
<div class="bbms-card p-3 mb-3 border border-primary-subtle bbms-no-print">
    <form method="post" class="row g-2 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="quick_add_hospital">
        <div class="col-md-5">
            <label class="form-label small fw-bold text-primary mb-1"><i class="bi bi-plus-circle me-1"></i>Add New Hospital / Regular Party (صرف نام اور فون)</label>
            <input type="text" name="hospital_name" class="form-control form-control-sm" placeholder="Hospital / Party Name *" required>
        </div>
        <div class="col-md-4">
            <label class="form-label small fw-semibold mb-1">Phone Number</label>
            <input type="text" name="contact_phone" class="form-control form-control-sm" placeholder="0300-1234567">
        </div>
        <div class="col-md-3">
            <button type="submit" class="btn btn-sm btn-primary w-100 fw-semibold"><i class="bi bi-hospital me-1"></i>Register Hospital Khata</button>
        </div>
    </form>
</div>
<?php endif; ?>

<?php if ($mode === 'supplier'):
    $filteredSuppliers = array_values(array_filter($supplierKhatas, function ($sk) use ($dueOnly, $searchQ) {
        if ($dueOnly && $sk['due_amount'] <= 0.009) return false;
        if ($searchQ !== '' && stripos($sk['name'], $searchQ) === false) return false;
        return true;
    }));
?>
<div class="bbms-card">
    <div class="bbms-card-header bg-danger-subtle text-danger fw-bold"><span><i class="bi bi-box-seam me-2"></i>Supplier Payable Khata (سپلائرز جن کو پیسے دینے ہیں)</span></div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light"><tr><th>Supplier Name</th><th>Last Date</th><th class="text-center">Bills (Due)</th><th class="text-end">Total Purchased</th><th class="text-end text-success">Paid</th><th class="text-end text-danger">Payable Due</th><th>Khata</th></tr></thead>
            <tbody>
                <?php foreach ($filteredSuppliers as $sk): ?>
                <tr>
                    <td class="fw-bold"><?= e($sk['name']) ?></td>
                    <td><?= e(format_date($sk['last_date'])) ?></td>
                    <td class="text-center"><?= (int)$sk['bill_count'] ?> <?= $sk['due_count'] > 0 ? '<span class="badge bg-danger">' . (int)$sk['due_count'] . ' due</span>' : '' ?></td>
                    <td class="text-end"><?= format_money($sk['total_amount']) ?></td>
                    <td class="text-end text-success"><?= format_money($sk['paid_amount']) ?></td>
                    <td class="text-end fw-bold <?= $sk['due_amount'] > 0 ? 'text-danger' : 'text-muted' ?>"><?= format_money($sk['due_amount']) ?></td>
                    <td><a href="<?= e(url('pages/party_ledger.php?mode=supplier&key=' . urlencode($sk['key']))) ?>" class="btn btn-sm btn-outline-danger py-0 px-2">Open Khata</a></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($filteredSuppliers)): ?><tr><td colspan="7" class="text-center text-muted py-4">No supplier accounts match the filter.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php else:
    $list = ($mode === 'hospital') ? $hospitalKhatas : $buyerKhatas;
    $filtered = array_values(array_filter($list, function ($k) use ($dueOnly, $searchQ) {
        if ($dueOnly && $k['balance_amount'] <= 0.009) return false;
        if ($searchQ !== '') {
            $hay = $k['name'] . ' ' . $k['phone'] . ' ' . $k['hospital_name'] . ' ' . implode(' ', $k['codes']);
            if (stripos($hay, $searchQ) === false) return false;
        }
        return true;
    }));
?>
<div class="bbms-card">
    <div class="bbms-card-header bg-primary-subtle text-primary fw-bold">
        <span><i class="bi bi-journal-text me-2"></i><?= $mode === 'hospital' ? 'Hospital / Regular Party Khatas' : 'Customer / Buyer Khatas (لینے ہیں)' ?></span>
        <span class="badge bg-primary"><?= count($filtered) ?> Account(s)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
                <tr>
                    <th>Party / Account Name</th>
                    <th>Code / Phone</th>
                    <th>Last Bill</th>
                    <th class="text-center">Total Bills (Due)</th>
                    <th class="text-end">Total Billed</th>
                    <th class="text-end text-success">Paid</th>
                    <th class="text-end text-primary">Receivable Due</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($filtered as $k): ?>
                <tr>
                    <td>
                        <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&key=' . urlencode($k['key']))) ?>" class="fw-bold text-decoration-none text-dark"><?= e($k['name']) ?></a>
                        <?php if ($mode === 'buyer' && $k['hospital_name'] !== ''): ?>
                        <div class="text-muted" style="font-size:0.74rem;"><?= e($k['hospital_name']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($k['codes'])): ?><code><?= e(implode(', ', array_slice($k['codes'], 0, 2))) ?><?= count($k['codes']) > 2 ? ' +' . (count($k['codes']) - 2) : '' ?></code><?php endif; ?>
                        <?php if ($k['phone'] !== ''): ?><div class="text-muted" style="font-size:0.74rem;"><?= e($k['phone']) ?></div><?php endif; ?>
                    </td>
                    <td><?= $k['last_date'] !== '' ? e(format_date($k['last_date'])) : '<span class="text-muted">—</span>' ?></td>
                    <td class="text-center"><?= (int)$k['bill_count'] ?> <?= $k['due_bill_count'] > 0 ? '<span class="badge bg-primary">' . (int)$k['due_bill_count'] . ' due</span>' : '' ?></td>
                    <td class="text-end"><?= format_money($k['total_amount']) ?></td>
                    <td class="text-end text-success"><?= format_money($k['paid_amount']) ?></td>
                    <td class="text-end fw-bold <?= $k['balance_amount'] > 0 ? 'text-primary' : 'text-muted' ?>"><?= format_money($k['balance_amount']) ?></td>
                    <td>
                        <div class="d-flex gap-1">
                            <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&key=' . urlencode($k['key']))) ?>" class="btn btn-sm btn-primary py-0 px-2 text-nowrap">
                                <?= $k['balance_amount'] > 0 ? 'Khata / Collect' : 'View Khata' ?>
                            </a>
                            <?php if ($mode === 'hospital'): ?>
                            <a href="<?= e(url('pages/quick_issue.php?mode=existing&party=' . urlencode('H:' . (int)$k['hospital_id']))) ?>" class="btn btn-sm btn-outline-danger py-0 px-2 text-nowrap" title="Issue Blood"><i class="bi bi-truck"></i></a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($filtered)): ?><tr><td colspan="8" class="text-center text-muted py-4">No party accounts found matching filter.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
