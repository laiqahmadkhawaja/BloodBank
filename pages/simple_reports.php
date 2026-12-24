<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('reports.view');

bbms_simple_defaults_ensure();

// Handle inline Due Payment Collection or Due Purchase Settlement
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $uid = (int)current_user()['id'];

    if ($action === 'collect_due_invoice') {
        require_any_perm(['finance.create', 'issues.issue']);
        $invId = (int)($_POST['invoice_id'] ?? 0);
        $payAmt = max(0.01, (float)($_POST['pay_amount'] ?? 0));
        $payMethod = trim((string)($_POST['payment_method'] ?? 'Cash'));
        if (stripos($payMethod, 'Due') !== false) {
            $payMethod = 'Cash';
        }

        db_begin();
        try {
            $inv = db_fetch_one("SELECT * FROM invoices WHERE id = ? AND is_deleted = 0 FOR UPDATE", [$invId], 'i');
            if (!$inv || (float)$inv['balance_amount'] <= 0) {
                throw new RuntimeException('No due balance remaining on this invoice.');
            }
            $collect = min((float)$inv['balance_amount'], $payAmt);
            $newPaid = round((float)$inv['paid_amount'] + $collect, 2);
            $newBal = max(0.0, round((float)$inv['total_amount'] - $newPaid, 2));
            $newStatus = $newBal <= 0.009 ? 'Paid' : 'Partially Paid';

            $rcptNo = next_document_number('receipt');
            db_insert(
                "INSERT INTO payments (receipt_number, invoice_id, hospital_id, payment_date, payment_method, amount, payment_type, notes, received_by, status)
                 VALUES (?, ?, ?, CURDATE(), ?, ?, 'Invoice Payment', ?, ?, 'Completed')",
                [$rcptNo, $invId, (int)$inv['hospital_id'], $payMethod, $collect, "Due payment collected ({$inv['invoice_number']})", $uid]
            );
            db_exec(
                "UPDATE invoices SET paid_amount = ?, balance_amount = ?, status = ? WHERE id = ?",
                [$newPaid, $newBal, $newStatus, $invId],
                'ddsi'
            );
            audit_log('DUE_PAYMENT_COLLECTED', 'finance', $invId, $inv['invoice_number'], null, ['collected' => $collect, 'remaining' => $newBal, 'method' => $payMethod]);
            db_commit();
            set_flash('success', "Collected " . format_money($collect) . " via {$payMethod} (Receipt {$rcptNo}).");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/simple_reports.php?tab=due');
    } elseif ($action === 'settle_due_expense') {
        require_any_perm(['finance.approve', 'inventory.create']);
        $expId = (int)($_POST['expense_id'] ?? 0);
        $payMethod = trim((string)($_POST['payment_method'] ?? 'Cash'));
        if (stripos($payMethod, 'Due') !== false) {
            $payMethod = 'Cash';
        }
        $exp = db_fetch_one("SELECT * FROM expenses WHERE id = ? AND is_deleted = 0", [$expId], 'i');
        if ($exp) {
            db_exec(
                "UPDATE expenses SET payment_method = ?, status = 'Approved', approved_by = ?, approved_at = NOW(), description = CONCAT(description, ?) WHERE id = ?",
                [$payMethod, $uid, " [Settled via {$payMethod} on " . date('Y-m-d') . "]", $expId],
                'sisi'
            );
            audit_log('DUE_PURCHASE_SETTLED', 'finance', $expId, $exp['expense_code'], null, ['method' => $payMethod]);
            set_flash('success', "Purchase payable {$exp['expense_code']} marked Paid via {$payMethod}.");
        }
        redirect('pages/simple_reports.php?tab=due');
    } elseif ($action === 'collect_khata_lumpsum') {
        require_any_perm(['finance.create', 'issues.issue']);
        $postMode = in_array($_POST['mode'] ?? 'buyer', ['buyer', 'hospital'], true) ? $_POST['mode'] : 'buyer';
        $postKey = trim((string)($_POST['party_key'] ?? ''));
        $payAmt = (float)($_POST['pay_amount'] ?? 0);
        $payMethod = trim((string)($_POST['payment_method'] ?? 'Cash'));
        try {
            $res = bbms_collect_khata_lumpsum($postMode, $postKey, $payAmt, $payMethod, date('Y-m-d'), '', 'Collected from Due Report', $uid);
            set_flash(
                'success',
                "Received " . format_money($res['applied']) . " from {$res['party_name']} via {$payMethod} across {$res['settled_invoices']} bill(s). Remaining Khata Due: " . format_money($res['remaining_due'])
            );
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/simple_reports.php?tab=due');
    } elseif ($action === 'approve_pending_unit') {
        require_any_perm(['inventory.create', 'inventory.approve', 'laboratory.approve']);
        try {
            $cnt = bbms_approve_pending_purchase_units([(int)($_POST['unit_id'] ?? 0)], $uid);
            set_flash('success', "Approved {$cnt} Pending Stock bag into Available Stock.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/simple_reports.php?tab=stock');
    } elseif ($action === 'cancel_return_issue') {
        require_any_perm(['issues.issue', 'returns.create', 'inventory.create', 'finance.create']);
        $retTab = in_array((string)($_POST['return_tab'] ?? 'sales'), ['sales', 'due'], true) ? (string)$_POST['return_tab'] : 'sales';
        $retFrom = bbms_parse_date((string)($_POST['return_from'] ?? ''), date('Y-m-01')) ?: date('Y-m-01');
        $retTo = bbms_parse_date((string)($_POST['return_to'] ?? ''), date('Y-m-d')) ?: date('Y-m-d');
        try {
            $res = bbms_cancel_or_return_issue((int)($_POST['issue_id'] ?? 0), 'Returned / Cancelled from Reports', $uid);
            set_flash('success', bbms_format_return_issue_flash($res));
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/simple_reports.php?tab=' . urlencode($retTab) . '&from=' . urlencode($retFrom) . '&to=' . urlencode($retTo));
    } elseif ($action === 'mark_issue_share_paid') {
        require_any_perm(['issues.issue', 'finance.create', 'reports.view']);
        $retTab = in_array((string)($_POST['return_tab'] ?? 'sales'), ['sales', 'due'], true) ? (string)$_POST['return_tab'] : 'sales';
        $retFrom = bbms_parse_date((string)($_POST['return_from'] ?? ''), date('Y-m-01')) ?: date('Y-m-01');
        $retTo = bbms_parse_date((string)($_POST['return_to'] ?? ''), date('Y-m-d')) ?: date('Y-m-d');
        try {
            $res = bbms_mark_issue_share_paid((int)($_POST['issue_id'] ?? 0), $uid);
            set_flash('success', "Share (" . format_money($res['share_amount']) . ") marked Paid in Cash for {$res['issue_code']}.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/simple_reports.php?tab=' . urlencode($retTab) . '&from=' . urlencode($retFrom) . '&to=' . urlencode($retTo));
    }
}

$fromDate = bbms_parse_date((string)($_GET['from'] ?? ''), date('Y-m-01')) ?: date('Y-m-01');
$toDate = bbms_parse_date((string)($_GET['to'] ?? ''), date('Y-m-d')) ?: date('Y-m-d');
$tab = trim((string)($_GET['tab'] ?? 'sales')); // sales | due | cash | stock | purchases
$sinceFilter = trim((string)($_GET['since'] ?? ''));
$untilFilter = trim((string)($_GET['until'] ?? ''));
$openingCashParam = max(0.0, (float)($_GET['opening'] ?? 0));

// Sales / Issues Summary (ONLY_FULL_GROUP_BY safe)
$salesRows = db_fetch_all(
    "SELECT bi.id AS issue_id, bi.issue_code, bi.voucher_number, bi.issue_datetime, bi.received_by,
            bi.ref_by, bi.share_amount, bi.share_paid,
            p.full_name AS patient_name, p.contact_phone, h.hospital_name,
            COALESCE((SELECT GROUP_CONCAT(CONCAT(bii.unit_barcode, ' (', bii.blood_group, ')') SEPARATOR ', ')
                      FROM blood_issue_items bii WHERE bii.issue_id = bi.id), '') AS bags_list,
            (SELECT COUNT(*) FROM blood_issue_items bii WHERE bii.issue_id = bi.id) AS bag_qty,
            COALESCE((SELECT inv.total_amount FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 ORDER BY inv.id DESC LIMIT 1), 0) AS total_amount,
            COALESCE((SELECT inv.paid_amount FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 ORDER BY inv.id DESC LIMIT 1), 0) AS paid_amount,
            COALESCE((SELECT inv.balance_amount FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 ORDER BY inv.id DESC LIMIT 1), 0) AS balance_amount,
            COALESCE((SELECT inv.status FROM invoices inv WHERE inv.issue_id = bi.id AND inv.is_deleted = 0 ORDER BY inv.id DESC LIMIT 1), 'Paid') AS inv_status
     FROM blood_issues bi
     INNER JOIN patients p ON p.id = bi.patient_id
     INNER JOIN hospitals h ON h.id = bi.hospital_id
     WHERE bi.status != 'Voided' AND DATE(bi.issue_datetime) BETWEEN ? AND ?
     ORDER BY bi.issue_datetime DESC",
    [$fromDate, $toDate]
);
$salesTotals = ['bags' => 0, 'total' => 0.0, 'paid' => 0.0, 'balance' => 0.0];
foreach ($salesRows as $sr) {
    $salesTotals['bags'] += (int)$sr['bag_qty'];
    $salesTotals['total'] += (float)$sr['total_amount'];
    $salesTotals['paid'] += (float)$sr['paid_amount'];
    $salesTotals['balance'] += (float)$sr['balance_amount'];
}

// Separate Due Payments Record (ONLY_FULL_GROUP_BY safe)
$rawDueInvoices = db_fetch_all(
    "SELECT inv.id AS invoice_id, inv.invoice_number, inv.invoice_date, inv.hospital_id, inv.patient_id, inv.total_amount, inv.paid_amount, inv.balance_amount, inv.status, inv.notes,
            bi.id AS issue_id, bi.issue_code, bi.voucher_number, bi.issue_datetime, bi.received_by,
            p.full_name AS patient_name, p.contact_phone, h.hospital_name,
            COALESCE((SELECT GROUP_CONCAT(CONCAT(bii.unit_barcode, ' (', bii.blood_group, ')') SEPARATOR ', ')
                      FROM blood_issue_items bii WHERE bii.issue_id = bi.id), '') AS bags_list
     FROM invoices inv
     INNER JOIN hospitals h ON h.id = inv.hospital_id
     LEFT JOIN patients p ON p.id = inv.patient_id
     LEFT JOIN blood_issues bi ON bi.id = inv.issue_id
     WHERE inv.is_deleted = 0 AND inv.status IN ('Unpaid', 'Partially Paid') AND inv.balance_amount > 0
     ORDER BY inv.invoice_date ASC, inv.id ASC"
);
$recVouchersPool = [];
$recHospPool = [];
foreach (bbms_fetch_active_ledger_vouchers('receivable') as $rv) {
    $rvScope = (string)($rv['party_scope'] ?? '');
    if (in_array($rvScope, ['patient', 'buyer'], true)) {
        $vk = trim((string)$rv['party_key']);
        $recVouchersPool[$vk] = round(($recVouchersPool[$vk] ?? 0.0) + (float)$rv['amount'], 2);
    } elseif ($rvScope === 'hospital' && (int)($rv['hospital_id'] ?? 0) > 0) {
        $hk = (int)$rv['hospital_id'] . '|' . strtolower(trim(preg_replace('/\s+/', ' ', (string)$rv['party_name'])));
        $recHospPool[$hk] = round(($recHospPool[$hk] ?? 0.0) + (float)$rv['amount'], 2);
    }
}
$dueInvoices = [];
foreach ($rawDueInvoices as $di) {
    $pName = trim((string)($di['patient_name'] ?: $di['hospital_name']));
    $pKey = bbms_party_key_from_row($pName, $di['contact_phone'] ?? '', (int)$di['hospital_id']);
    $hkMatch = (int)$di['hospital_id'] . '|' . strtolower(trim(preg_replace('/\s+/', ' ', $pName)));
    $bal = round((float)$di['balance_amount'], 2);
    if (($recVouchersPool[$pKey] ?? 0.0) > 0.009) {
        $apply = min($bal, $recVouchersPool[$pKey]);
        $recVouchersPool[$pKey] = round($recVouchersPool[$pKey] - $apply, 2);
        $bal = round($bal - $apply, 2);
        $di['paid_amount'] = round((float)$di['paid_amount'] + $apply, 2);
    }
    if ($bal > 0.009 && ($recHospPool[$hkMatch] ?? 0.0) > 0.009) {
        $apply = min($bal, $recHospPool[$hkMatch]);
        $recHospPool[$hkMatch] = round($recHospPool[$hkMatch] - $apply, 2);
        $bal = round($bal - $apply, 2);
        $di['paid_amount'] = round((float)$di['paid_amount'] + $apply, 2);
    }
    $di['balance_amount'] = $bal;
    if ($bal > 0.009) {
        $dueInvoices[] = $di;
    }
}
$dueInvoices = array_reverse($dueInvoices);

$dueKhatas = bbms_get_receivable_khatas('buyer', true);
$totalDueReceivable = 0.0;
foreach ($dueInvoices as $di) {
    $totalDueReceivable += (float)$di['balance_amount'];
}

$rawDuePurchases = db_fetch_all(
    "SELECT * FROM expenses
     WHERE is_deleted = 0 AND payment_method LIKE '%Due%' AND status != 'Voided'
     ORDER BY expense_date ASC, id ASC"
);
$payVouchersPool = [];
foreach (bbms_fetch_active_ledger_vouchers('payable') as $pv) {
    $vKey = strtolower(trim(preg_replace('/\s+/', ' ', (string)($pv['party_name'] ?: $pv['party_key']))));
    $payVouchersPool[$vKey] = round(($payVouchersPool[$vKey] ?? 0.0) + (float)$pv['amount'], 2);
}
$duePurchases = [];
foreach ($rawDuePurchases as $dp) {
    $vKey = strtolower(trim(preg_replace('/\s+/', ' ', (string)($dp['vendor_name'] ?: 'General Supplier'))));
    $amt = round((float)$dp['amount'], 2);
    if (($payVouchersPool[$vKey] ?? 0.0) > 0.009) {
        $apply = min($amt, $payVouchersPool[$vKey]);
        $payVouchersPool[$vKey] = round($payVouchersPool[$vKey] - $apply, 2);
        $amt = round($amt - $apply, 2);
    }
    $dp['amount'] = $amt;
    if ($amt > 0.009) {
        $duePurchases[] = $dp;
    }
}
$duePurchases = array_reverse($duePurchases);
$unpaidIssueShares = db_fetch_all(
    "SELECT bi.id AS issue_id, bi.issue_code, bi.voucher_number, bi.issue_datetime, bi.ref_by, bi.share_amount,
            p.full_name AS patient_name, h.hospital_name
     FROM blood_issues bi
     INNER JOIN patients p ON p.id = bi.patient_id
     INNER JOIN hospitals h ON h.id = bi.hospital_id
     WHERE bi.status != 'Voided' AND bi.share_amount > 0 AND bi.share_paid = 0
     ORDER BY bi.issue_datetime DESC, bi.id DESC"
);
$totalDuePayable = 0.0;
foreach ($duePurchases as $dp) {
    $totalDuePayable += (float)$dp['amount'];
}
foreach ($unpaidIssueShares as $us) {
    $totalDuePayable += (float)$us['share_amount'];
}

$cashMethods = array_values(array_filter(get_lookups('payment_method'), fn($pm) => stripos($pm['item_label'], 'Due') === false));

// Stock & Expiry Report (All Active & Expired Bags)
$stockRows = db_fetch_all(
    "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.inventory_status, bu.expiry_date,
            bu.collection_datetime, bu.volume_ml, bc.short_code AS comp_code, d.donor_type, d.full_name AS source_name,
            DATEDIFF(bu.expiry_date, CURDATE()) AS days_left
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     INNER JOIN donors d ON d.id = bu.donor_id
     WHERE bu.is_deleted = 0 AND bu.inventory_status IN ('Available','Reserved','Expired','Quarantine')
     ORDER BY FIELD(bu.inventory_status, 'Expired','Available','Reserved','Quarantine'), bu.expiry_date ASC"
);

$pendingStockRows = bbms_get_pending_stock_units();

// Purchases & Donations Stock-In Summary
$stockInRows = db_fetch_all(
    "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.expiry_date, bu.inventory_status,
            bu.collection_datetime, bc.short_code AS comp_code, d.donor_type, d.full_name AS source_name
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     INNER JOIN donors d ON d.id = bu.donor_id
     WHERE bu.is_deleted = 0 AND COALESCE(bu.notes, '') NOT LIKE 'Direct Bleed %: Issued]%' AND DATE(bu.collection_datetime) BETWEEN ? AND ?
     ORDER BY bu.collection_datetime DESC",
    [$fromDate, $toDate]
);

// Cash & Bank Receipts / Payouts Breakdown (linked from Daily Handover Total Cash card)
$cashWherePay = ($sinceFilter !== '' && $untilFilter !== '')
    ? "py.created_at BETWEEN ? AND ?"
    : ($sinceFilter !== '' ? "py.created_at >= ?" : "py.payment_date BETWEEN ? AND ?");
$cashPayParams = ($sinceFilter !== '' && $untilFilter !== '')
    ? [$sinceFilter, $untilFilter]
    : ($sinceFilter !== '' ? [$sinceFilter] : [$fromDate, $toDate]);
$cashPaymentRows = db_fetch_all(
    "SELECT py.*, inv.invoice_number, h.hospital_name, p.full_name AS patient_name,
            COALESCE(u.full_name, 'Staff') AS staff_name
     FROM payments py
     LEFT JOIN invoices inv ON inv.id = py.invoice_id
     LEFT JOIN hospitals h ON h.id = py.hospital_id
     LEFT JOIN patients p ON p.id = inv.patient_id
     LEFT JOIN users u ON u.id = py.received_by
     WHERE py.status = 'Completed' AND {$cashWherePay}
     ORDER BY py.id DESC",
    $cashPayParams
);

$cashWhereExp = ($sinceFilter !== '' && $untilFilter !== '')
    ? "ex.created_at BETWEEN ? AND ?"
    : ($sinceFilter !== '' ? "ex.created_at >= ?" : "ex.expense_date BETWEEN ? AND ?");
$cashExpParams = ($sinceFilter !== '' && $untilFilter !== '')
    ? [$sinceFilter, $untilFilter]
    : ($sinceFilter !== '' ? [$sinceFilter] : [$fromDate, $toDate]);
$cashExpenseRows = db_fetch_all(
    "SELECT ex.*, COALESCE(u.full_name, 'Staff') AS staff_name
     FROM expenses ex
     LEFT JOIN users u ON u.id = ex.created_by
     WHERE ex.is_deleted = 0 AND ex.status != 'Voided' AND ex.payment_method NOT LIKE '%Due%' AND {$cashWhereExp}
     ORDER BY ex.id DESC",
    $cashExpParams
);

$cashSummaryTotals = ['cash_in' => 0.0, 'bank_in' => 0.0, 'cash_refund' => 0.0, 'cash_out' => 0.0, 'bank_out' => 0.0];
foreach ($cashPaymentRows as $cp) {
    $amt = (float)$cp['amount'];
    $isCash = (strtolower(trim((string)$cp['payment_method'])) === 'cash');
    if ((int)$cp['is_refund'] === 1) {
        if ($isCash) $cashSummaryTotals['cash_refund'] += $amt;
    } else {
        if ($isCash) $cashSummaryTotals['cash_in'] += $amt;
        else $cashSummaryTotals['bank_in'] += $amt;
    }
}
foreach ($cashExpenseRows as $ce) {
    $amt = (float)$ce['amount'];
    if (strtolower(trim((string)$ce['payment_method'])) === 'cash') $cashSummaryTotals['cash_out'] += $amt;
    else $cashSummaryTotals['bank_out'] += $amt;
}
$netCashHandBreakdown = round($openingCashParam + $cashSummaryTotals['cash_in'] - $cashSummaryTotals['cash_refund'] - $cashSummaryTotals['cash_out'], 2);

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if ($tab === 'stock') {
        $csv = array_map(fn($r) => [bbms_display_bag_no($r['barcode']), $r['confirmed_blood_group'] ?: $r['initial_blood_group'], $r['comp_code'], bbms_unit_screening_method((int)$r['id']), $r['source_name'], format_date($r['expiry_date']), $r['days_left'], $r['inventory_status']], $stockRows);
        stream_csv('stock_expiry_report.csv', ['Bag #', 'Blood Group', 'Component', 'Screening', 'Source', 'Expiry Date', 'Days Left', 'Status'], $csv);
    } elseif ($tab === 'purchases') {
        $csv = array_map(fn($r) => [format_date($r['collection_datetime']), bbms_display_bag_no($r['barcode']), $r['confirmed_blood_group'] ?: $r['initial_blood_group'], $r['comp_code'], $r['donor_type'], $r['source_name'], format_date($r['expiry_date']), $r['inventory_status']], $stockInRows);
        stream_csv('stock_in_report.csv', ['Date', 'Bag #', 'Blood Group', 'Component', 'Type', 'Donor/Supplier', 'Expiry', 'Status'], $csv);
    } elseif ($tab === 'due') {
        $csv = array_map(fn($r) => [format_date($r['invoice_date']), $r['invoice_number'], $r['voucher_number'] ?? '', $r['patient_name'] ?? '', $r['contact_phone'] ?? '', $r['hospital_name'], bbms_format_bags_list($r['bags_list'] ?? ''), $r['total_amount'], $r['paid_amount'], $r['balance_amount']], $dueInvoices);
        stream_csv('due_payments_report.csv', ['Date', 'Invoice #', 'Voucher #', 'Patient/Buyer', 'Phone', 'Hospital', 'Bags', 'Total', 'Paid', 'Receivable Due Balance'], $csv);
    } elseif ($tab === 'cash') {
        $csv = [];
        foreach ($cashPaymentRows as $cp) {
            $csv[] = [format_datetime($cp['created_at']), $cp['receipt_number'], ((int)$cp['is_refund'] === 1 ? 'Refund' : 'Receipt'), $cp['patient_name'] ?: ($cp['hospital_name'] ?: 'Counter'), $cp['payment_method'], $cp['amount'], $cp['notes'] ?: $cp['payment_type']];
        }
        foreach ($cashExpenseRows as $ce) {
            $csv[] = [format_datetime($ce['created_at']), $ce['expense_code'], 'Paid Out', $ce['vendor_name'] ?: $ce['category'], $ce['payment_method'], '-' . $ce['amount'], $ce['description']];
        }
        stream_csv('cash_details_report.csv', ['Date/Time', 'Ref #', 'Type', 'Party / Vendor', 'Method', 'Amount', 'Notes'], $csv);
    } else {
        $csv = array_map(fn($r) => [format_date($r['issue_datetime']), $r['voucher_number'], $r['patient_name'], $r['hospital_name'], bbms_format_bags_list($r['bags_list'] ?? ''), $r['bag_qty'], $r['total_amount'], $r['paid_amount'], $r['balance_amount']], $salesRows);
        stream_csv('sales_issues_report.csv', ['Date', 'Voucher #', 'Patient/Buyer', 'Hospital', 'Bags', 'Qty', 'Total', 'Paid', 'Due Balance'], $csv);
    }
}

$page_title = 'Stock, Expiry, Sales & Due Reports';
$page_subtitle = 'اسٹاک، ایکسپائری، سیل اور واجب الادا رپورٹس — View stock bags, expiry alerts, sales, and separate Due payments';
$breadcrumbs = [['label' => 'Sales & Reports']];
$page_actions = '<a href="' . e(url('pages/daily_report.php')) . '" class="btn btn-sm btn-success bbms-no-print"><i class="bi bi-clipboard2-data me-1"></i>Daily Stock &amp; Shift Report</a>';
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="bbms-card p-3 mb-3 bbms-no-print">
    <form method="get" class="row g-2 align-items-end">
        <input type="hidden" name="tab" value="<?= e($tab) ?>">
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">From Date (DD/MM/YYYY)</label>
            <input type="text" name="from" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y', strtotime($fromDate))) ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">To Date (DD/MM/YYYY)</label>
            <input type="text" name="to" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y', strtotime($toDate))) ?>" placeholder="DD/MM/YYYY">
        </div>
        <div class="col-md-6 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-blood"><i class="bi bi-funnel me-1"></i>Apply Filter</button>
            <a href="<?= e(url('pages/simple_reports.php?tab=' . urlencode($tab) . '&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate) . '&export=csv')) ?>" class="btn btn-sm btn-outline-success"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Export CSV</a>
            <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer me-1"></i>Print</button>
        </div>
    </form>
</div>

<ul class="nav nav-tabs mb-3 bbms-no-print">
    <li class="nav-item">
        <a class="nav-link <?= $tab === 'sales' ? 'active fw-bold' : '' ?>" href="<?= e(url('pages/simple_reports.php?tab=sales&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate))) ?>">
            <i class="bi bi-cash-stack me-1"></i>Sales / Blood Issued (<?= count($salesRows) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $tab === 'due' ? 'active fw-bold text-danger' : 'text-danger' ?>" href="<?= e(url('pages/simple_reports.php?tab=due&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate))) ?>">
            <i class="bi bi-exclamation-circle me-1"></i>Due Payments Record (<?= count($dueInvoices) + count($duePurchases) + count($unpaidIssueShares) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $tab === 'cash' ? 'active fw-bold text-success' : 'text-success' ?>" href="<?= e(url('pages/simple_reports.php?tab=cash&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate))) ?>">
            <i class="bi bi-wallet2 me-1"></i>Cash &amp; Receipts (<?= count($cashPaymentRows) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $tab === 'stock' ? 'active fw-bold' : '' ?>" href="<?= e(url('pages/simple_reports.php?tab=stock&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate))) ?>">
            <i class="bi bi-droplet-half me-1"></i>Stock &amp; Expiry Status (<?= count($stockRows) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $tab === 'purchases' ? 'active fw-bold' : '' ?>" href="<?= e(url('pages/simple_reports.php?tab=purchases&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate))) ?>">
            <i class="bi bi-box-arrow-in-down me-1"></i>Stock In: Donations &amp; Purchases (<?= count($stockInRows) ?>)
        </a>
    </li>
</ul>

<?php if ($tab === 'sales'): ?>
<div class="row g-2 mb-3">
    <div class="col-6 col-md-3"><div class="bbms-stat-card py-2 px-3"><div class="small text-muted">Bags Sold / Issued</div><div class="fs-4 fw-bold text-primary"><?= $salesTotals['bags'] ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card py-2 px-3"><div class="small text-muted">Total Sales Amount</div><div class="fs-4 fw-bold text-dark"><?= format_money($salesTotals['total']) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card py-2 px-3"><div class="small text-muted">Collected / Paid</div><div class="fs-4 fw-bold text-success"><?= format_money($salesTotals['paid']) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card py-2 px-3"><div class="small text-muted">Due / Unpaid</div><div class="fs-4 fw-bold text-danger"><?= format_money($salesTotals['balance']) ?></div></div></div>
</div>
<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small" id="srSalesTable" data-sortable="1">
            <thead class="table-light"><tr><th>Date</th><th>Voucher #</th><th>Patient / Hospital</th><th>Bags Issued</th><th>Qty</th><th class="text-end">Total</th><th class="text-end">Paid</th><th class="text-end">Due</th><th>Ref / Share</th><th data-no-sort="1">Report</th></tr></thead>
            <tbody>
                <?php foreach ($salesRows as $sr):
                    $srShare = (float)($sr['share_amount'] ?? 0);
                    $srSharePaid = !empty($sr['share_paid']);
                ?>
                <tr>
                    <td><?= e(format_datetime($sr['issue_datetime'])) ?></td>
                    <td><code><?= e($sr['voucher_number']) ?></code></td>
                    <td><?= e($sr['patient_name']) ?><div class="text-muted" style="font-size:0.72rem;"><?= e($sr['hospital_name']) ?> <?= $sr['contact_phone'] ? ' &bull; ' . e($sr['contact_phone']) : '' ?></div></td>
                    <td><?= e(bbms_format_bags_list($sr['bags_list'] ?? '')) ?></td>
                    <td><?= (int)$sr['bag_qty'] ?></td>
                    <td class="text-end fw-semibold"><?= format_money($sr['total_amount']) ?></td>
                    <td class="text-end text-success"><?= format_money($sr['paid_amount']) ?></td>
                    <td class="text-end fw-bold <?= (float)$sr['balance_amount'] > 0 ? 'text-danger' : 'text-muted' ?>"><?= (float)$sr['balance_amount'] > 0 ? format_money($sr['balance_amount']) : '—' ?></td>
                    <td>
                        <?php if (!empty($sr['ref_by'])): ?><div class="small fw-semibold text-dark"><?= e($sr['ref_by']) ?></div><?php endif; ?>
                        <?php if ($srShare > 0.009): ?>
                        <div class="d-inline-flex align-items-center gap-1">
                            <span class="badge <?= $srSharePaid ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger' ?>">
                                <?= format_money($srShare) ?><?= $srSharePaid ? ' ✓' : '' ?>
                            </span>
                            <?php if (!$srSharePaid): ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('Mark Share (<?= e(format_money($srShare)) ?>) Paid in Cash?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="mark_issue_share_paid">
                                <input type="hidden" name="issue_id" value="<?= (int)$sr['issue_id'] ?>">
                                <input type="hidden" name="return_tab" value="sales">
                                <input type="hidden" name="return_from" value="<?= e($fromDate) ?>">
                                <input type="hidden" name="return_to" value="<?= e($toDate) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-success py-0 px-1 text-nowrap" style="font-size:0.72rem;">Pay Share</button>
                            </form>
                            <?php endif; ?>
                        </div>
                        <?php elseif (empty($sr['ref_by'])): ?><span class="text-muted">—</span><?php endif; ?>
                    </td>
                    <td>
                        <div class="d-flex gap-1">
                            <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$sr['issue_id'])) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" title="Print Bill"><i class="bi bi-receipt"></i></a>
                            <a href="<?= e(url('pages/issue_report.php?id=' . (int)$sr['issue_id'])) ?>" class="btn btn-sm btn-outline-danger py-0 px-2" title="Print Report"><i class="bi bi-printer"></i></a>
                            <?php if (has_any_perm(['issues.issue', 'returns.create', 'inventory.create', 'finance.create'])): ?>
                            <?= bbms_render_return_issue_form(
                                (int)$sr['issue_id'],
                                (string)($sr['patient_name'] ?: $sr['hospital_name']),
                                '<input type="hidden" name="return_tab" value="sales"><input type="hidden" name="return_from" value="' . e($fromDate) . '"><input type="hidden" name="return_to" value="' . e($toDate) . '">',
                                'btn btn-sm btn-outline-danger py-0 px-2',
                                'Return'
                            ) ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($salesRows)): ?><tr><td colspan="10" class="text-center text-muted py-4">No sales/issues in selected date range.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php elseif ($tab === 'due'):
    $netDue = $totalDueReceivable - $totalDuePayable;
    $duePartyNames = [];
    foreach ($dueKhatas as $dk) {
        $n = trim((string)$dk['name']);
        if ($n !== '') $duePartyNames[strtolower($n)] = $n;
        $hn = trim((string)$dk['hospital_name']);
        if ($hn !== '' && $hn !== 'Walk-In / Direct Counter') $duePartyNames[strtolower($hn)] = $hn;
    }
    foreach ($dueInvoices as $di) {
        $n = trim((string)($di['patient_name'] ?: ''));
        if ($n !== '') $duePartyNames[strtolower($n)] = $n;
        $hn = trim((string)($di['hospital_name'] ?? ''));
        if ($hn !== '' && $hn !== 'Walk-In / Direct Counter') $duePartyNames[strtolower($hn)] = $hn;
    }
    foreach ($duePurchases as $dp) {
        $vn = trim((string)($dp['vendor_name'] ?? ''));
        if ($vn !== '') $duePartyNames[strtolower($vn)] = $vn;
    }
    ksort($duePartyNames);
?>
<div class="bbms-card p-3 mb-3 border border-primary-subtle bbms-no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-5">
            <label class="form-label small fw-bold text-primary mb-1"><i class="bi bi-search me-1"></i>Search Party (لینے اور دینے والا کھاتہ ایک ساتھ دیکھیں)</label>
            <select id="duePartySelect" class="form-select form-select-sm" data-searchable="1">
                <option value="">-- All Due Parties (تمام پارٹیز) --</option>
                <?php foreach ($duePartyNames as $dpName): ?>
                <option value="<?= e($dpName) ?>"><?= e($dpName) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-5">
            <label class="form-label small fw-semibold mb-1">Or Type Name / Phone / Bag (Live Filter)</label>
            <input type="text" id="duePartySearch" class="form-control form-control-sm" placeholder="Type party, hospital, or phone...">
        </div>
        <div class="col-md-2">
            <button type="button" id="duePartyReset" class="btn btn-sm btn-outline-secondary w-100">Show All</button>
        </div>
    </div>
    <div id="duePartySummaryBar" class="alert alert-light border py-2 px-3 small mt-2 mb-0 d-none d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <strong id="dpsName"></strong> &bull;
            <span class="khata-rec fw-bold">Receivable (لینے ہیں): <span id="dpsRec"></span></span> &bull;
            <span class="khata-pay fw-bold">Payable (دینے ہیں): <span id="dpsPay"></span></span> &bull;
            <span class="fw-bold">Net: <span id="dpsNet"></span></span>
        </div>
        <a href="#" id="dpsKhataLink" class="btn btn-sm btn-dark py-0 px-2">Open Combined Khata</a>
    </div>
</div>

<style>
.due-pane-btn { cursor: pointer; transition: transform .12s ease, box-shadow .12s ease, opacity .12s ease; }
.due-pane-btn:hover { transform: translateY(-1px); box-shadow: 0 3px 10px rgba(0,0,0,0.08); }
.due-pane-btn.is-active { box-shadow: 0 0 0 2px currentColor; }
.due-pane-btn:not(.is-active) { opacity: 0.84; }
</style>
<div class="row g-2 mb-3">
    <div class="col-md-4">
        <div class="bbms-stat-card py-2 px-3 border-start border-4 khata-rec-border khata-rec-bg due-pane-btn is-active" data-due-pane="rec" role="button" tabindex="0">
            <div class="small fw-bold khata-rec"><i class="bi bi-arrow-down-left-circle me-1"></i>RECEIVABLE DUE (پیسے لینے ہیں)</div>
            <div class="fs-4 fw-bold khata-rec"><?= format_money($totalDueReceivable) ?> <span class="fs-6 text-muted fw-normal">(<?= count($dueInvoices) ?> sales)</span></div>
            <div class="text-muted" style="font-size:0.74rem;">Click to view Receivable list &bull; Patients / Hospitals owe us</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="bbms-stat-card py-2 px-3 border-start border-4 khata-pay-border khata-pay-bg due-pane-btn" data-due-pane="pay" role="button" tabindex="0">
            <div class="small fw-bold khata-pay"><i class="bi bi-arrow-up-right-circle me-1"></i>PAYABLE DUE (پیسے دینے ہیں)</div>
            <div class="fs-4 fw-bold khata-pay"><?= format_money($totalDuePayable) ?> <span class="fs-6 text-muted fw-normal">(<?= count($duePurchases) ?> purchases<?= count($unpaidIssueShares) > 0 ? ' + ' . count($unpaidIssueShares) . ' shares' : '' ?>)</span></div>
            <div class="text-muted" style="font-size:0.74rem;">Click to view Payable list &bull; Suppliers &amp; Referral Shares</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="bbms-stat-card py-2 px-3 border-start border-4 border-dark due-pane-btn" data-due-pane="all" role="button" tabindex="0">
            <div class="small fw-bold text-dark">NET DUE POSITION (Show Both)</div>
            <div class="fs-4 fw-bold <?= $netDue >= 0 ? 'khata-rec' : 'khata-pay' ?>"><?= format_money(abs($netDue)) ?> <span class="fs-6 fw-normal"><?= $netDue >= 0 ? '(Net Receivable)' : '(Net Payable)' ?></span></div>
            <div class="text-muted" style="font-size:0.74rem;">Click to show both Receivable &amp; Payable together</div>
        </div>
    </div>
</div>

<?php if (!empty($dueKhatas)): ?>
<div class="bbms-card mb-3 border khata-rec-border due-sec-rec">
    <div class="bbms-card-header khata-rec-bg fw-bold">
        <span><i class="bi bi-journal-text khata-rec me-2"></i>PARTY KHATA SUMMARY — پارٹی وار کھاتہ اور اکٹھی وصولی (Combined Due per Party)</span>
        <a href="<?= e(url('pages/party_ledger.php')) ?>" class="btn btn-sm btn-khata-rec py-1 px-2 bbms-no-print fw-semibold"><i class="bi bi-journal-text me-1"></i>Open Full Khata Module</a>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small" id="srDueSummaryTable" data-sortable="1">
            <thead class="table-light">
                <tr>
                    <th>Party / Customer</th>
                    <th>Hospital</th>
                    <th class="text-center">Due Bills</th>
                    <th class="text-end">Total Billed</th>
                    <th class="text-end text-success">Paid</th>
                    <th class="text-end khata-rec">Total Party Due</th>
                    <th class="bbms-no-print" data-no-sort="1">Receive Lump-Sum (اکٹھی وصولی)</th>
                    <th class="bbms-no-print" data-no-sort="1">Khata</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($dueKhatas as $dk):
                    $dkSearch = strtolower(trim($dk['name'] . ' ' . $dk['phone'] . ' ' . $dk['hospital_name']));
                ?>
                <tr class="due-filter-row" data-due-section="summary" data-due-party="<?= e(strtolower(trim($dk['name']))) ?>" data-due-amt="<?= e($dk['balance_amount']) ?>" data-due-search="<?= e($dkSearch) ?>">
                    <td>
                        <a href="<?= e(url('pages/party_ledger.php?mode=buyer&key=' . urlencode($dk['key']))) ?>" class="fw-bold text-decoration-none text-dark"><?= e($dk['name']) ?></a>
                        <?= $dk['phone'] !== '' ? '<div class="text-muted" style="font-size:0.72rem;">' . e($dk['phone']) . '</div>' : '' ?>
                    </td>
                    <td>
                        <a href="<?= e(url('pages/party_ledger.php?mode=hospital&key=' . urlencode((string)$dk['hospital_id']))) ?>" class="text-decoration-none"><?= e($dk['hospital_name']) ?></a>
                    </td>
                    <td class="text-center"><span class="badge khata-rec-badge badge-due-bills"><?= (int)$dk['due_bill_count'] ?> Bill(s)</span></td>
                    <td class="text-end"><?= format_money($dk['total_amount']) ?></td>
                    <td class="text-end text-success"><?= format_money($dk['paid_amount']) ?></td>
                    <td class="text-end fw-bold khata-rec"><?= format_money($dk['balance_amount']) ?></td>
                    <td class="bbms-no-print">
                        <form method="post" class="d-flex gap-1 align-items-center" onsubmit="return confirm('Collect payment from <?= e(addslashes($dk['name'])) ?>?\nAmount: PKR ' + (this.pay_amount.value || '0') + ' (' + this.payment_method.value + ')');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="collect_khata_lumpsum">
                            <input type="hidden" name="mode" value="buyer">
                            <input type="hidden" name="party_key" value="<?= e($dk['key']) ?>">
                            <input type="number" step="0.01" min="0.01" max="<?= e(number_format($dk['balance_amount'], 2, '.', '')) ?>" name="pay_amount" class="form-control form-control-sm" style="width:92px;" value="<?= e(number_format($dk['balance_amount'], 2, '.', '')) ?>" required>
                            <select name="payment_method" class="form-select form-select-sm" style="width:105px;">
                                <?php foreach ($cashMethods as $cm): ?><option value="<?= e($cm['item_label']) ?>"><?= e($cm['item_label']) ?></option><?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-sm btn-khata-rec text-nowrap fw-semibold" title="Auto-settle oldest bills first">Collect</button>
                        </form>
                    </td>
                    <td class="bbms-no-print">
                        <a href="<?= e(url('pages/party_ledger.php?mode=buyer&key=' . urlencode($dk['key']))) ?>" class="btn btn-sm btn-outline-khata-rec py-1 px-2 text-nowrap fw-semibold">Khata</a>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<div class="bbms-card mb-3 border khata-rec-border due-sec-rec">
    <div class="bbms-card-header khata-rec-bg fw-bold">
        <span><i class="bi bi-arrow-down-left-circle-fill me-2"></i>RECEIVABLE DUE — پیسے لینے ہیں (Blood Issue / Sales to Patients &amp; Hospitals)</span>
        <span class="badge khata-rec-badge"><?= count($dueInvoices) ?> Pending</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small" id="srDueTable" data-sortable="1">
            <thead class="table-light"><tr><th>Date</th><th>Invoice / Voucher</th><th>Patient / Buyer &amp; Hospital</th><th>Bags</th><th class="text-end">Total</th><th class="text-end">Paid</th><th class="text-end khata-rec">Receivable Due</th><th class="bbms-no-print" data-no-sort="1">Collect Payment</th></tr></thead>
            <tbody>
                <?php foreach ($dueInvoices as $di):
                    $diSearch = strtolower(trim(($di['patient_name'] ?? '') . ' ' . ($di['contact_phone'] ?? '') . ' ' . ($di['hospital_name'] ?? '') . ' ' . ($di['invoice_number'] ?? '')));
                ?>
                <tr class="due-filter-row" data-due-section="receivable" data-due-amt="<?= e($di['balance_amount']) ?>" data-due-search="<?= e($diSearch) ?>">
                    <td><?= e(format_date($di['invoice_date'])) ?></td>
                    <td>
                        <code><?= e($di['invoice_number']) ?></code>
                        <?php if ($di['issue_id']): ?>
                        <div class="d-flex gap-2 align-items-center">
                            <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$di['issue_id'])) ?>" class="small text-decoration-none"><i class="bi bi-receipt"></i> Bill</a>
                            <a href="<?= e(url('pages/issue_report.php?id=' . (int)$di['issue_id'])) ?>" class="small text-decoration-none text-danger"><?= e($di['voucher_number']) ?></a>
                        </div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php $rowKhataKey = bbms_party_key_from_row((string)($di['patient_name'] ?: $di['hospital_name']), $di['contact_phone'] ?? '', (int)$di['hospital_id']); ?>
                        <a href="<?= e(url('pages/party_ledger.php?mode=buyer&key=' . urlencode($rowKhataKey))) ?>" class="fw-bold text-decoration-none text-dark"><?= e($di['patient_name'] ?: '—') ?></a> <?= $di['contact_phone'] ? '<span class="text-muted">(' . e($di['contact_phone']) . ')</span>' : '' ?>
                        <div class="text-muted" style="font-size:0.75rem;"><a href="<?= e(url('pages/party_ledger.php?mode=hospital&key=' . urlencode((string)$di['hospital_id']))) ?>" class="text-muted text-decoration-none"><?= e($di['hospital_name']) ?></a><?= $di['received_by'] ? ' &bull; Recv: ' . e($di['received_by']) : '' ?></div>
                    </td>
                    <td><?= e(bbms_format_bags_list($di['bags_list'] ?? '') ?: '—') ?></td>
                    <td class="text-end"><?= format_money($di['total_amount']) ?></td>
                    <td class="text-end text-success"><?= format_money($di['paid_amount']) ?></td>
                    <td class="text-end fw-bold khata-rec"><?= format_money($di['balance_amount']) ?></td>
                    <td class="bbms-no-print">
                        <div class="d-flex gap-1 align-items-center flex-wrap">
                            <form method="post" class="d-flex gap-1 align-items-center" onsubmit="return confirm('Collect payment for <?= e(addslashes($di['invoice_number'])) ?> (<?= e(addslashes($di['patient_name'] ?: $di['hospital_name'])) ?>)?\nAmount: PKR ' + (this.pay_amount.value || '0') + ' (' + this.payment_method.value + ')');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="collect_due_invoice">
                                <input type="hidden" name="invoice_id" value="<?= (int)$di['invoice_id'] ?>">
                                <input type="number" step="0.01" min="0.01" max="<?= e($di['balance_amount']) ?>" name="pay_amount" class="form-control form-control-sm" style="width:90px;" value="<?= e($di['balance_amount']) ?>" required>
                                <select name="payment_method" class="form-select form-select-sm" style="width:105px;">
                                    <?php foreach ($cashMethods as $cm): ?><option value="<?= e($cm['item_label']) ?>"><?= e($cm['item_label']) ?></option><?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-sm btn-khata-rec text-nowrap fw-semibold">Collect</button>
                            </form>
                            <?php if (!empty($di['issue_id']) && has_any_perm(['issues.issue', 'returns.create', 'inventory.create', 'finance.create'])): ?>
                            <?= bbms_render_return_issue_form(
                                (int)$di['issue_id'],
                                (string)($di['patient_name'] ?: $di['hospital_name']),
                                '<input type="hidden" name="return_tab" value="due"><input type="hidden" name="return_from" value="' . e($fromDate) . '"><input type="hidden" name="return_to" value="' . e($toDate) . '">',
                                'btn btn-sm btn-outline-danger text-nowrap',
                                'Return Bag'
                            ) ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($dueInvoices)): ?><tr><td colspan="8" class="text-center text-muted py-4">No receivable due from patients/hospitals.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="bbms-card border khata-pay-border mb-3 due-sec-pay d-none">
    <div class="bbms-card-header khata-pay-bg fw-bold">
        <span><i class="bi bi-arrow-up-right-circle-fill me-2"></i>PAYABLE DUE — پیسے دینے ہیں (Stock In / Purchases from Suppliers)</span>
        <span class="badge khata-pay-badge"><?= count($duePurchases) ?> Pending</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small" id="srPayableTable" data-sortable="1">
            <thead class="table-light"><tr><th>Code</th><th>Date</th><th>Supplier</th><th>Description</th><th class="text-end khata-pay">Payable Due</th><th class="bbms-no-print" data-no-sort="1">Pay Supplier</th></tr></thead>
            <tbody>
                <?php foreach ($duePurchases as $dp):
                    $dpSearch = strtolower(trim(($dp['vendor_name'] ?? '') . ' ' . ($dp['expense_code'] ?? '') . ' ' . ($dp['description'] ?? '')));
                ?>
                <tr class="due-filter-row" data-due-section="payable" data-due-amt="<?= e($dp['amount']) ?>" data-due-search="<?= e($dpSearch) ?>">
                    <td><code><?= e($dp['expense_code']) ?></code></td>
                    <td><?= e(format_date($dp['expense_date'])) ?></td>
                    <td class="fw-semibold"><?= e($dp['vendor_name'] ?: '—') ?></td>
                    <td><?= e($dp['description']) ?></td>
                    <td class="text-end fw-bold khata-pay"><?= format_money($dp['amount']) ?></td>
                    <td class="bbms-no-print">
                        <form method="post" class="d-flex gap-1">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="settle_due_expense">
                            <input type="hidden" name="expense_id" value="<?= (int)$dp['id'] ?>">
                            <select name="payment_method" class="form-select form-select-sm" style="width:110px;">
                                <?php foreach ($cashMethods as $cm): ?><option value="<?= e($cm['item_label']) ?>"><?= e($cm['item_label']) ?></option><?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-sm btn-khata-pay text-nowrap fw-semibold">Mark Paid</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($duePurchases)): ?><tr><td colspan="6" class="text-center text-muted py-4">No payable due to suppliers.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if (!empty($unpaidIssueShares)): ?>
<div class="bbms-card border khata-pay-border due-sec-pay d-none">
    <div class="bbms-card-header khata-pay-bg fw-bold">
        <span><i class="bi bi-person-badge khata-pay me-2"></i>REFERRAL / DOCTOR SHARES PAYABLE (ریفرل شیئر — پیسے دینے ہیں)</span>
        <span class="badge khata-pay-badge"><?= count($unpaidIssueShares) ?> Unpaid</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light"><tr><th>Issue / Voucher #</th><th>Date</th><th>Ref By</th><th>Patient / Hospital</th><th class="text-end khata-pay">Share (دینے ہیں)</th><th class="bbms-no-print">Action</th></tr></thead>
            <tbody>
                <?php foreach ($unpaidIssueShares as $us):
                    $usSearch = strtolower(trim(($us['ref_by'] ?? '') . ' ' . $us['patient_name'] . ' ' . $us['hospital_name'] . ' ' . $us['issue_code']));
                ?>
                <tr class="due-filter-row" data-due-section="payable" data-due-amt="<?= e($us['share_amount']) ?>" data-due-search="<?= e($usSearch) ?>">
                    <td><code><?= e($us['issue_code']) ?></code></td>
                    <td><?= e(format_datetime($us['issue_datetime'])) ?></td>
                    <td class="fw-bold"><?= e($us['ref_by'] ?: '—') ?></td>
                    <td><?= e($us['patient_name']) ?> <span class="text-muted">(<?= e($us['hospital_name']) ?>)</span></td>
                    <td class="text-end fw-bold khata-pay"><?= format_money($us['share_amount']) ?></td>
                    <td class="bbms-no-print">
                        <form method="post" class="d-inline" onsubmit="return confirm('Pay Share (<?= e(format_money($us['share_amount'])) ?>) in Cash for <?= e($us['issue_code']) ?>?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="mark_issue_share_paid">
                            <input type="hidden" name="issue_id" value="<?= (int)$us['issue_id'] ?>">
                            <input type="hidden" name="return_tab" value="due">
                            <input type="hidden" name="return_from" value="<?= e($fromDate) ?>">
                            <input type="hidden" name="return_to" value="<?= e($toDate) ?>">
                            <button type="submit" class="btn btn-sm btn-khata-pay text-nowrap fw-semibold">Pay Share (Cash)</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php elseif ($tab === 'stock'): ?>
<?php if (!empty($pendingStockRows)): ?>
<div class="bbms-card mb-3 border border-warning">
    <div class="bbms-card-header bg-warning-subtle text-dark fw-bold">
        <span><i class="bi bi-hourglass-split text-warning me-2"></i>Pending Stock Awaiting Approval (پینڈنگ اسٹاک — ابھی دستیاب اسٹاک میں شامل نہیں)</span>
        <span class="badge bg-warning text-dark"><?= count($pendingStockRows) ?> Pending</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small" id="srPendingStockTable" data-sortable="1">
            <thead class="table-light"><tr><th>Date</th><th>Bag #</th><th>Group</th><th>Comp</th><th>Source</th><th>Expiry</th><th class="bbms-no-print" data-no-sort="1">Approve</th></tr></thead>
            <tbody>
                <?php foreach ($pendingStockRows as $ps): $psBag = bbms_display_bag_no($ps['barcode']); ?>
                <tr>
                    <td><?= e(format_date($ps['collection_datetime'])) ?></td>
                    <td><?= $psBag !== '' ? '<code>' . e($psBag) . '</code>' : '<span class="text-muted">—</span>' ?></td>
                    <td><?= blood_group_badge($ps['confirmed_blood_group'] ?: $ps['initial_blood_group']) ?></td>
                    <td><?= e($ps['comp_code']) ?></td>
                    <td><?= e($ps['supplier_name']) ?></td>
                    <td><?= e(format_date($ps['expiry_date'])) ?></td>
                    <td class="bbms-no-print">
                        <?php if (has_any_perm(['inventory.create', 'inventory.approve', 'laboratory.approve'])): ?>
                        <form method="post" class="d-inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="approve_pending_unit">
                            <input type="hidden" name="unit_id" value="<?= (int)$ps['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-success py-0 px-2">Approve &rarr; Available</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small" id="srStockTable" data-sortable="1">
            <thead class="table-light"><tr><th>Bag #</th><th>Blood Group</th><th>Comp</th><th>Screening</th><th>Source (Donor/Vendor)</th><th>Expiry Date</th><th>Days Left</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($stockRows as $st):
                    $days = (int)$st['days_left'];
                    $expBadge = $days < 0 ? '<span class="badge bg-danger">Expired</span>' : ($days <= 7 ? '<span class="badge bg-warning text-dark">' . $days . 'd left</span>' : '<span class="badge bg-success-subtle text-success">' . $days . 'd</span>');
                ?>
                <tr>
                    <?php $stBag = bbms_display_bag_no($st['barcode']); ?>
                    <td><?= $stBag !== '' ? '<code>' . e($stBag) . '</code>' : '<span class="text-muted">—</span>' ?></td>
                    <td><?= blood_group_badge($st['confirmed_blood_group'] ?: $st['initial_blood_group']) ?></td>
                    <td><?= e($st['comp_code']) ?></td>
                    <td><span class="badge bg-light text-dark border"><?= e(bbms_unit_screening_method((int)$st['id'])) ?></span></td>
                    <td><?= e($st['source_name']) ?> <span class="text-muted">(<?= e($st['donor_type'] === 'External Purchase' ? 'Purchased' : 'Donor') ?>)</span></td>
                    <td><?= e(format_date($st['expiry_date'])) ?></td>
                    <td><?= $expBadge ?></td>
                    <td><?= status_badge($st['inventory_status']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($stockRows)): ?><tr><td colspan="8" class="text-center text-muted py-4">No active stock bags found.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php elseif ($tab === 'cash'): ?>
<?php if ($sinceFilter !== ''): ?>
<div class="alert alert-info py-2 px-3 small mb-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div><i class="bi bi-clock-history me-1"></i><strong>Shift Cash Window:</strong> Showing receipts &amp; payouts since <strong><?= e(format_datetime($sinceFilter)) ?></strong><?= $untilFilter !== '' ? ' until ' . e(format_datetime($untilFilter)) : '' ?></div>
    <a href="<?= e(url('pages/simple_reports.php?tab=cash&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate))) ?>" class="btn btn-sm btn-outline-dark py-0 px-2">Show Full Date Range</a>
</div>
<?php endif; ?>
<div class="row g-2 mb-3">
    <div class="col-6 col-md-3"><div class="bbms-stat-card py-2 px-3"><div class="small text-muted">Opening + Cash In</div><div class="fs-5 fw-bold text-success"><?= format_money($openingCashParam + $cashSummaryTotals['cash_in']) ?></div><div style="font-size:0.72rem;" class="text-muted">Open: <?= format_money($openingCashParam) ?> | In: <?= format_money($cashSummaryTotals['cash_in']) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card py-2 px-3"><div class="small text-muted">Bank / Online In</div><div class="fs-5 fw-bold text-primary"><?= format_money($cashSummaryTotals['bank_in']) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card py-2 px-3"><div class="small text-muted">Cash Paid Out</div><div class="fs-5 fw-bold text-danger"><?= format_money($cashSummaryTotals['cash_out'] + $cashSummaryTotals['cash_refund']) ?></div></div></div>
    <div class="col-6 col-md-3"><div class="bbms-stat-card py-2 px-3 border-success border-2"><div class="small text-muted fw-semibold">Net Cash in Hand</div><div class="fs-5 fw-bold text-success"><?= format_money($netCashHandBreakdown) ?></div></div></div>
</div>
<div class="row g-3">
    <div class="col-lg-6">
        <div class="bbms-card h-100">
            <div class="bbms-card-header"><span><i class="bi bi-cash-coin text-success me-2"></i>Receipts Collected (<?= count($cashPaymentRows) ?>)</span></div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 small">
                    <thead class="table-light"><tr><th>Time / Receipt</th><th>Party / Details</th><th>Method</th><th class="text-end">Amount</th></tr></thead>
                    <tbody>
                        <?php foreach ($cashPaymentRows as $cp): ?>
                        <tr>
                            <td><code><?= e($cp['receipt_number']) ?></code><div class="text-muted" style="font-size:0.7rem;"><?= e(format_datetime($cp['created_at'])) ?></div></td>
                            <td><div class="fw-semibold"><?= e($cp['patient_name'] ?: ($cp['hospital_name'] ?: 'Counter')) ?></div><small class="text-muted"><?= e($cp['notes'] ?: $cp['payment_type']) ?></small></td>
                            <td><span class="badge <?= strtolower(trim((string)$cp['payment_method'])) === 'cash' ? 'bg-success-subtle text-success' : 'bg-primary-subtle text-primary' ?>"><?= e($cp['payment_method']) ?></span></td>
                            <td class="text-end fw-bold <?= (int)$cp['is_refund'] === 1 ? 'text-danger' : 'text-success' ?>"><?= (int)$cp['is_refund'] === 1 ? '-' : '' ?><?= format_money($cp['amount']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($cashPaymentRows)): ?><tr><td colspan="4" class="text-center text-muted py-4">No receipts recorded in this window.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="bbms-card h-100">
            <div class="bbms-card-header"><span><i class="bi bi-receipt-cutoff text-danger me-2"></i>Cash / Bank Paid Out (<?= count($cashExpenseRows) ?>)</span></div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 small">
                    <thead class="table-light"><tr><th>Date / Code</th><th>Vendor / Details</th><th>Method</th><th class="text-end">Amount</th></tr></thead>
                    <tbody>
                        <?php foreach ($cashExpenseRows as $ce): ?>
                        <tr>
                            <td><code><?= e($ce['expense_code']) ?></code><div class="text-muted" style="font-size:0.7rem;"><?= e(format_datetime($ce['created_at'])) ?></div></td>
                            <td><div class="fw-semibold"><?= e($ce['vendor_name'] ?: $ce['category']) ?></div><small class="text-muted"><?= e($ce['description']) ?></small></td>
                            <td><span class="badge bg-secondary-subtle text-dark"><?= e($ce['payment_method']) ?></span></td>
                            <td class="text-end fw-bold text-danger"><?= format_money($ce['amount']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($cashExpenseRows)): ?><tr><td colspan="4" class="text-center text-muted py-4">No cash/bank payouts in this window.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php else: ?>
<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light"><tr><th>Date</th><th>Bag #</th><th>Blood Group</th><th>Comp</th><th>Screening</th><th>Type</th><th>Donor / Supplier</th><th>Expiry</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($stockInRows as $si): ?>
                <tr>
                    <td><?= e(format_datetime($si['collection_datetime'])) ?></td>
                    <?php $siBag = bbms_display_bag_no($si['barcode']); ?>
                    <td><?= $siBag !== '' ? '<code>' . e($siBag) . '</code>' : '<span class="text-muted">—</span>' ?></td>
                    <td><?= blood_group_badge($si['confirmed_blood_group'] ?: $si['initial_blood_group']) ?></td>
                    <td><?= e($si['comp_code']) ?></td>
                    <td><span class="badge bg-light text-dark border"><?= e(bbms_unit_screening_method((int)$si['id'])) ?></span></td>
                    <td><?= e($si['donor_type'] === 'External Purchase' ? 'Bulk Purchase' : 'Donation') ?></td>
                    <td><?= e($si['source_name']) ?></td>
                    <td><?= e(format_date($si['expiry_date'])) ?></td>
                    <td><?= status_badge($si['inventory_status']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($stockInRows)): ?><tr><td colspan="9" class="text-center text-muted py-4">No stock-in records in selected date range.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php
$extra_scripts = '';
if ($tab === 'due') {
    $extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const sel = document.getElementById("duePartySelect");
    const inp = document.getElementById("duePartySearch");
    const rst = document.getElementById("duePartyReset");
    const bar = document.getElementById("duePartySummaryBar");
    function applyDueFilter(qRaw) {
        const q = (qRaw || "").trim().toLowerCase();
        let recSum = 0, paySum = 0;
        document.querySelectorAll("tr.due-filter-row").forEach(function(tr){
            const hay = tr.getAttribute("data-due-search") || "";
            const ok = !q || hay.indexOf(q) !== -1;
            tr.style.display = ok ? "" : "none";
            if (ok) {
                const sec = tr.getAttribute("data-due-section");
                const amt = parseFloat(tr.getAttribute("data-due-amt") || "0");
                if (sec === "receivable") recSum += amt;
                else if (sec === "payable") paySum += amt;
            }
        });
        if (bar) {
            if (q) {
                setDuePane("all");
                const net = recSum - paySum;
                document.getElementById("dpsName").textContent = "Party Filter: " + (qRaw || "").trim();
                document.getElementById("dpsRec").textContent = "PKR " + recSum.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
                document.getElementById("dpsPay").textContent = "PKR " + paySum.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
                document.getElementById("dpsNet").textContent = "PKR " + Math.abs(net).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2}) + (net >= 0 ? " (Net Receivable)" : " (Net Payable)");
                document.getElementById("dpsKhataLink").href = ' . json_encode(url('pages/party_ledger.php?mode=all&party=')) . ' + encodeURIComponent((qRaw || "").trim());
                bar.classList.remove("d-none");
            } else {
                bar.classList.add("d-none");
            }
        }
    }
    if (sel) {
        sel.addEventListener("change", function(){
            if (inp) inp.value = this.value;
            applyDueFilter(this.value);
        });
    }
    if (inp) {
        inp.addEventListener("input", function(){
            if (sel && sel.value !== "") { sel.value = ""; sel.dispatchEvent(new Event("bbms:sync")); }
            applyDueFilter(this.value);
        });
    }
    if (rst) {
        rst.addEventListener("click", function(){
            if (inp) inp.value = "";
            if (sel) { sel.value = ""; sel.dispatchEvent(new Event("bbms:sync")); }
            applyDueFilter("");
        });
    }
    const dueBtns = document.querySelectorAll(".due-pane-btn[data-due-pane]");
    function setDuePane(pane) {
        dueBtns.forEach(function(b){ b.classList.toggle("is-active", b.getAttribute("data-due-pane") === pane); });
        document.querySelectorAll(".due-sec-rec").forEach(function(el){
            el.classList.toggle("d-none", pane === "pay");
        });
        document.querySelectorAll(".due-sec-pay").forEach(function(el){
            el.classList.toggle("d-none", pane === "rec");
        });
    }
    dueBtns.forEach(function(b){
        b.addEventListener("click", function(){ setDuePane(b.getAttribute("data-due-pane")); });
        b.addEventListener("keydown", function(e){
            if (e.key === "Enter" || e.key === " ") { e.preventDefault(); setDuePane(b.getAttribute("data-due-pane")); }
        });
    });
});
</script>';
}
include __DIR__ . '/../includes/layout_end.php'; ?>
