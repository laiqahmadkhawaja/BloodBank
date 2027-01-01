<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('reports.view');

bbms_simple_defaults_ensure();

$modeRaw = (string)($_GET['mode'] ?? (isset($_GET['party']) ? 'all' : 'party'));
$mode = in_array($modeRaw, ['party', 'patient', 'all', 'buyer', 'hospital', 'supplier'], true) ? $modeRaw : 'party';
$selectedKey = trim((string)($_GET['key'] ?? ''));
$selectedPartyParam = trim((string)($_GET['party'] ?? ''));
$searchQ = trim((string)($_GET['q'] ?? ''));
$dueOnly = isset($_GET['show']) ? ($_GET['show'] === 'due') : in_array($mode, ['hospital', 'supplier'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $uid = (int)current_user()['id'];
    $returnParty = trim((string)($_POST['return_party'] ?? ''));
    $returnModeRaw = (string)($_POST['return_mode'] ?? 'party');
    $returnMode = in_array($returnModeRaw, ['party', 'all'], true) ? $returnModeRaw : 'party';

    if ($action === 'void_payment_receipt') {
        if (!is_admin()) {
            set_flash('danger', 'Only Admin / Super Admin can reverse a payment receipt.');
            redirect('pages/party_ledger.php?mode=' . urlencode($returnMode) . ($returnParty !== '' ? '&party=' . urlencode($returnParty) : ''));
        }
        $payId = (int)($_POST['payment_id'] ?? 0);
        try {
            db_begin();
            $pay = db_fetch_one("SELECT * FROM payments WHERE id = ? AND status != 'Voided' FOR UPDATE", [$payId], 'i');
            if (!$pay) {
                throw new RuntimeException('Payment receipt not found or already reversed.');
            }
            $invId = (int)($pay['invoice_id'] ?? 0);
            db_exec("UPDATE payments SET status = 'Voided', notes = CONCAT(COALESCE(notes,''), ?) WHERE id = ?", [" [Reversed by " . (current_user()['full_name'] ?? 'Admin') . " on " . date('d/m/Y h:i A') . "]", $payId], 'si');
            if ($invId > 0) {
                $inv = db_fetch_one("SELECT id, invoice_number, total_amount FROM invoices WHERE id = ? FOR UPDATE", [$invId], 'i');
                if ($inv) {
                    $paidSum = (float)db_fetch_val("SELECT COALESCE(SUM(CASE WHEN is_refund = 1 THEN -amount ELSE amount END), 0) FROM payments WHERE invoice_id = ? AND status = 'Completed'", [$invId], 'i');
                    $newPaid = max(0.0, round($paidSum, 2));
                    $newBal = max(0.0, round((float)$inv['total_amount'] - $newPaid, 2));
                    $newStat = $newBal <= 0.009 ? 'Paid' : ($newPaid > 0.009 ? 'Partially Paid' : 'Unpaid');
                    db_exec("UPDATE invoices SET paid_amount = ?, balance_amount = ?, status = ? WHERE id = ?", [$newPaid, $newBal, $newStat, $invId], 'ddsi');
                }
            }
            audit_log('PAYMENT_RECEIPT_VOIDED', 'finance', $payId, (string)$pay['receipt_number'], ['amount' => $pay['amount'], 'invoice_id' => $invId], ['status' => 'Voided']);
            db_commit();
            set_flash('success', "Receipt {$pay['receipt_number']} (" . format_money($pay['amount']) . ") reversed safely. Invoice balance restored.");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', $e->getMessage());
        }
        $postModeRaw = (string)($_POST['mode'] ?? 'party');
        $postKey = trim((string)($_POST['party_key'] ?? ''));
        if ($returnParty !== '') {
            redirect('pages/party_ledger.php?mode=' . urlencode($returnMode) . '&party=' . urlencode($returnParty));
        }
        redirect('pages/party_ledger.php?mode=' . urlencode($postModeRaw) . ($postKey !== '' ? '&key=' . urlencode($postKey) : ''));
    } elseif ($action === 'void_ledger_voucher') {
        if (!is_admin()) {
            set_flash('danger', 'Only Admin / Super Admin can reverse a ledger voucher.');
        } else {
            $vId = (int)($_POST['voucher_id'] ?? 0);
            try {
                $row = bbms_void_ledger_voucher($vId, $uid);
                set_flash('success', "Voucher {$row['voucher_code']} (" . format_money($row['amount']) . ") reversed safely. Ledger balance restored.");
            } catch (Throwable $e) {
                set_flash('danger', $e->getMessage());
            }
        }
        $postModeRaw = (string)($_POST['mode'] ?? 'party');
        $postKey = trim((string)($_POST['party_key'] ?? ''));
        if ($returnParty !== '') {
            redirect('pages/party_ledger.php?mode=' . urlencode($returnMode) . '&party=' . urlencode($returnParty));
        }
        redirect('pages/party_ledger.php?mode=' . urlencode($postModeRaw) . ($postKey !== '' ? '&key=' . urlencode($postKey) : ''));
    } elseif ($action === 'collect_khata_lumpsum') {
        require_any_perm(['finance.create', 'issues.issue']);
        $postModeRaw = (string)($_POST['mode'] ?? 'patient');
        $postMode = in_array($postModeRaw, ['patient', 'buyer', 'hospital'], true) ? $postModeRaw : 'patient';
        $postKey = trim((string)($_POST['party_key'] ?? ''));
        $payAmt = (float)($_POST['pay_amount'] ?? 0);
        $payMethod = trim((string)($_POST['payment_method'] ?? 'Cash'));
        $payDate = trim((string)($_POST['payment_date'] ?? date('d/m/Y')));
        $refNo = trim((string)($_POST['reference_no'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));
        $returnTo = trim((string)($_POST['return_to'] ?? ''));

        try {
            $res = bbms_collect_khata_lumpsum($postMode, $postKey, $payAmt, $payMethod, $payDate, $refNo, $notes, $uid);
            $vTag = !empty($res['voucher_code']) ? " [Voucher {$res['voucher_code']}]" : '';
            set_flash(
                'success',
                "Received " . format_money($res['applied']) . " from {$res['party_name']} via {$payMethod}{$vTag}. Old bills remain fixed. Remaining Khata Due: " . format_money($res['remaining_due'])
            );
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        if ($returnTo === 'due') {
            redirect('pages/simple_reports.php?tab=due');
        }
        if ($returnParty !== '') {
            redirect('pages/party_ledger.php?mode=' . urlencode($returnMode) . '&party=' . urlencode($returnParty));
        }
        redirect('pages/party_ledger.php?mode=' . urlencode($postMode) . '&key=' . urlencode($postKey));
    } elseif ($action === 'record_supplier_payment_voucher' || $action === 'settle_supplier_expense') {
        require_any_perm(['finance.approve', 'inventory.create']);
        $expId = (int)($_POST['expense_id'] ?? 0);
        $vendorKey = trim((string)($_POST['party_key'] ?? ''));
        $payMethod = trim((string)($_POST['payment_method'] ?? 'Cash'));
        $payDate = trim((string)($_POST['payment_date'] ?? date('d/m/Y')));
        $refNo = trim((string)($_POST['reference_no'] ?? ''));
        $payNote = trim((string)($_POST['pay_note'] ?? $_POST['notes'] ?? ''));
        if (stripos($payMethod, 'Due') !== false) {
            $payMethod = 'Cash';
        }
        try {
            $expVendor = '';
            $expRefNote = '';
            if ($expId > 0) {
                $exp = db_fetch_one("SELECT * FROM expenses WHERE id = ? AND is_deleted = 0", [$expId], 'i');
                if (!$exp) {
                    throw new RuntimeException('Purchase expense record not found.');
                }
                $expVendor = trim((string)($exp['vendor_name'] ?: $vendorKey));
                if ($vendorKey === '') {
                    $vendorKey = $expVendor;
                }
                $expRefNote = "Ref bill {$exp['expense_code']}" . ($payNote !== '' ? " — {$payNote}" : '');
                $payAmtRaw = (float)($_POST['pay_amount'] ?? (float)$exp['amount']);
            } else {
                $expVendor = $vendorKey;
                $expRefNote = $payNote;
                $payAmtRaw = (float)($_POST['pay_amount'] ?? 0);
            }

            if ($expVendor === '') {
                throw new RuntimeException('Supplier name is required.');
            }
            $suppliersNow = bbms_get_supplier_khatas();
            $targetSup = null;
            foreach ($suppliersNow as $skRow) {
                if (strcasecmp(trim((string)$skRow['key']), $expVendor) === 0 || strcasecmp(trim((string)$skRow['name']), $expVendor) === 0) {
                    $targetSup = $skRow;
                    break;
                }
            }
            $supDue = $targetSup ? round((float)$targetSup['due_amount'], 2) : 0.0;
            if ($supDue <= 0.009) {
                throw new RuntimeException("No payable due remaining for {$expVendor}.");
            }
            $payAmt = ($payAmtRaw > 0) ? round($payAmtRaw, 2) : $supDue;
            if ($payAmt > $supDue + 0.01) {
                throw new RuntimeException('Payment (' . format_money($payAmt) . ') cannot exceed remaining payable due (' . format_money($supDue) . ').');
            }
            $payAmt = min($payAmt, $supDue);

            $voucher = bbms_record_ledger_voucher(
                'payable',
                'supplier',
                $targetSup ? (string)$targetSup['key'] : $expVendor,
                $targetSup ? (string)$targetSup['name'] : $expVendor,
                null,
                $payAmt,
                $payMethod,
                $payDate,
                $refNo,
                $expRefNote,
                $uid
            );
            $remDue = max(0.0, round($supDue - $payAmt, 2));
            set_flash(
                'success',
                "Paid " . format_money($payAmt) . " to " . ($targetSup['name'] ?? $expVendor) . " via {$payMethod} [Voucher {$voucher['voucher_code']}]. Old bills remain fixed. Remaining Payable Due: " . format_money($remDue) . "."
            );
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        if ($returnParty !== '') {
            redirect('pages/party_ledger.php?mode=' . urlencode($returnMode) . '&party=' . urlencode($returnParty));
        }
        redirect('pages/party_ledger.php?mode=supplier&key=' . urlencode($vendorKey));
    } elseif ($action === 'update_supplier_expense') {
        require_any_perm(['finance.approve', 'inventory.create']);
        $expId = (int)($_POST['expense_id'] ?? 0);
        $newMethod = trim((string)($_POST['new_method'] ?? ''));
        $newVendor = isset($_POST['new_vendor']) ? trim((string)$_POST['new_vendor']) : null;
        $newAmt = isset($_POST['new_amount']) && (float)$_POST['new_amount'] > 0 ? (float)$_POST['new_amount'] : null;
        try {
            $updated = bbms_update_supplier_expense_payment($expId, $newMethod, $newVendor, $newAmt, $uid);
            set_flash('success', "Updated {$updated['expense_code']} ({$updated['vendor_name']}): Payment method is now '{$updated['payment_method']}' (" . format_money($updated['amount']) . ").");
            if ($returnParty !== '' && $newVendor !== null && $newVendor !== '') {
                $returnParty = $newVendor;
            }
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        if ($returnParty !== '') {
            redirect('pages/party_ledger.php?mode=' . urlencode($returnMode) . '&party=' . urlencode($returnParty));
        }
        redirect('pages/party_ledger.php?mode=supplier&key=' . urlencode((string)($_POST['party_key'] ?? '')));
    } elseif ($action === 'delete_supplier_expense') {
        require_any_perm(['finance.approve', 'inventory.create', 'finance.create']);
        $expId = (int)($_POST['expense_id'] ?? 0);
        try {
            $delRes = bbms_delete_supplier_expense($expId, $uid);
            $extra = $delRes['removed_bags'] > 0 ? " ({$delRes['removed_bags']} untouched stock bag(s) also removed)" : '';
            set_flash('success', "Deleted Payable Entry {$delRes['expense_code']}{$extra}.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        if ($returnParty !== '') {
            redirect('pages/party_ledger.php?mode=' . urlencode($returnMode) . '&party=' . urlencode($returnParty));
        }
        redirect('pages/party_ledger.php?mode=supplier&key=' . urlencode((string)($_POST['party_key'] ?? '')));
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
    } elseif ($action === 'add_manual_khata') {
        require_any_perm(['issues.issue', 'hospitals.create', 'finance.create', 'inventory.create']);
        try {
            $pName = trim((string)($_POST['party_name'] ?? ''));
            $pPhone = trim((string)($_POST['party_phone'] ?? ''));
            $eTypeRaw = (string)($_POST['entry_type'] ?? 'none');
            $eType = in_array($eTypeRaw, ['none', 'receivable', 'payable', 'note'], true) ? $eTypeRaw : 'none';
            $amt = ($eType === 'note') ? 0.0 : max(0, (float)($_POST['amount'] ?? 0));
            $desc = trim((string)($_POST['description'] ?? ''));
            $eDate = trim((string)($_POST['entry_date'] ?? ''));
            $res = bbms_add_manual_party_khata_entry($pName, $pPhone, $eType, $amt, $desc, $uid, $eDate !== '' ? $eDate : null);
            $msg = "Party '{$res['name']}' saved in Khata.";
            if ($eType === 'note') {
                $msg = "Added Khata Note for '{$res['name']}'.";
            } elseif ($amt > 0 && $eType === 'receivable') {
                $msg = "Added Receivable (لینے ہیں) " . format_money($amt) . " for '{$res['name']}'.";
            } elseif ($amt > 0 && $eType === 'payable') {
                $msg = "Added Payable (دینے ہیں) " . format_money($amt) . " for '{$res['name']}'.";
            }
            set_flash('success', $msg);
            redirect('pages/party_ledger.php?mode=' . urlencode($returnMode) . '&party=' . urlencode($res['name']));
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/party_ledger.php?mode=' . urlencode($returnMode));
        }
    } elseif ($action === 'update_receivable_invoice') {
        require_any_perm(['issues.issue', 'hospitals.create', 'finance.create', 'finance.approve']);
        try {
            $invId = (int)($_POST['invoice_id'] ?? 0);
            $newAmt = (float)($_POST['new_amount'] ?? 0);
            $newDate = trim((string)($_POST['new_date'] ?? ''));
            $newDesc = trim((string)($_POST['new_description'] ?? ''));
            $res = bbms_update_receivable_invoice($invId, $newAmt, $newDate, $newDesc, $uid);
            set_flash('success', "Updated Receivable Entry {$res['invoice_number']}.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/party_ledger.php?mode=' . urlencode($returnMode) . ($returnParty !== '' ? '&party=' . urlencode($returnParty) : ''));
    } elseif ($action === 'delete_receivable_invoice') {
        require_any_perm(['issues.issue', 'hospitals.create', 'finance.create', 'finance.approve']);
        try {
            $invId = (int)($_POST['invoice_id'] ?? 0);
            $res = bbms_delete_receivable_invoice($invId, $uid);
            set_flash('success', "Deleted Receivable Entry {$res['invoice_number']}.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/party_ledger.php?mode=' . urlencode($returnMode) . ($returnParty !== '' ? '&party=' . urlencode($returnParty) : ''));
    } elseif ($action === 'add_manual_patient_khata') {
        require_any_perm(['issues.issue', 'patients.create', 'finance.create']);
        $postModeRaw = (string)($_POST['mode'] ?? 'patient');
        $postMode = in_array($postModeRaw, ['patient', 'buyer'], true) ? $postModeRaw : 'patient';
        try {
            $patName = trim((string)($_POST['patient_name'] ?? ''));
            $patPhone = trim((string)($_POST['patient_phone'] ?? ''));
            $patBg = trim((string)($_POST['blood_group'] ?? 'O+'));
            $patHospId = (int)($_POST['hospital_id'] ?? 0);
            $eType = (string)($_POST['entry_type'] ?? 'none');
            $amt = ($eType === 'receivable') ? max(0, (float)($_POST['amount'] ?? 0)) : 0.0;
            $desc = trim((string)($_POST['description'] ?? ''));
            $res = bbms_add_manual_patient_khata_entry($patName, $patPhone, $patBg, $patHospId, $amt, $desc, $uid);
            $msg = "Patient '{$res['name']}' ({$res['patient_code']}) saved in Patient Khata.";
            if ($amt > 0) {
                $msg = "Added Receivable (لینے ہیں) " . format_money($amt) . " to Patient Khata '{$res['name']}'.";
            }
            set_flash('success', $msg);
            redirect('pages/party_ledger.php?mode=' . urlencode($postMode) . '&key=' . urlencode($res['key']));
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/party_ledger.php?mode=' . urlencode($postMode));
        }
    } elseif ($action === 'cancel_return_issue') {
        require_any_perm(['issues.issue', 'returns.create', 'inventory.create', 'finance.create']);
        $retUrl = trim((string)($_POST['return_to'] ?? ''));
        try {
            $res = bbms_cancel_or_return_issue((int)($_POST['issue_id'] ?? 0), 'Returned / Cancelled from Party Khata', $uid);
            set_flash('success', bbms_format_return_issue_flash($res));
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        if ($retUrl !== '' && str_starts_with($retUrl, 'pages/party_ledger.php')) {
            redirect($retUrl);
        }
        redirect('pages/party_ledger.php?mode=' . urlencode($returnMode) . ($returnParty !== '' ? '&party=' . urlencode($returnParty) : ''));
    } elseif ($action === 'delete_party_khata') {
        require_any_perm(['issues.issue', 'hospitals.create', 'finance.create', 'finance.approve']);
        $delName = trim((string)($_POST['party_name'] ?? ''));
        $delHospId = (int)($_POST['hospital_id'] ?? 0);
        try {
            $removed = bbms_delete_zero_balance_party_khata($delName, $delHospId, $uid);
            set_flash('success', "Party Khata '{$removed}' removed safely (all historical bills/receipts & shift cash remain intact).");
            redirect('pages/party_ledger.php?mode=' . urlencode($returnMode));
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/party_ledger.php?mode=' . urlencode($returnMode) . ($delName !== '' ? '&party=' . urlencode($delName) : ''));
        }
    }
}

$cashMethods = array_values(array_filter(get_lookups('payment_method'), fn($pm) => stripos($pm['item_label'], 'Due') === false));
$bloodGroups = get_blood_groups();
$activeHospitals = db_fetch_all("SELECT id, hospital_code, hospital_name FROM hospitals WHERE is_deleted = 0 AND status = 'Active' ORDER BY hospital_name ASC");

$isPatientScope = in_array($mode, ['patient', 'buyer'], true);
$patientKhatas = bbms_get_receivable_khatas('patient', false);
$buyerKhatas = ($mode === 'buyer') ? bbms_get_receivable_khatas('buyer', false) : $patientKhatas;
$hospitalKhatas = bbms_get_receivable_khatas('hospital', false);
$supplierKhatas = bbms_get_supplier_khatas();
$unifiedParties = $isPatientScope
    ? []
    : bbms_get_unified_party_directory($mode === 'all');

$activePatientOrBuyerList = ($mode === 'buyer') ? $buyerKhatas : $patientKhatas;
$totalPatientReceivable = array_sum(array_column($patientKhatas, 'balance_amount'));
$duePatientCount = count(array_filter($patientKhatas, fn($k) => $k['balance_amount'] > 0.009));

$totalPartyReceivable = array_sum(array_column($hospitalKhatas, 'balance_amount'));
$duePartyRecCount = count(array_filter($hospitalKhatas, fn($k) => $k['balance_amount'] > 0.009));
$totalReceivableAll = $isPatientScope ? $totalPatientReceivable : $totalPartyReceivable;
$dueBuyerCount = $isPatientScope ? $duePatientCount : $duePartyRecCount;
$totalPayableAll = array_sum(array_column($supplierKhatas, 'due_amount'));

// Selected Party Detail
$selectedUnified = null;
$selectedKhata = null;
$selectedSupplier = null;
$ledgerTimeline = [];

if (in_array($mode, ['party', 'all'], true) && $selectedPartyParam !== '') {
    $normTarget = strtolower(trim(preg_replace('/\s+/', ' ', $selectedPartyParam)));
    foreach ($unifiedParties as $up) {
        if ($up['norm_key'] === $normTarget || strcasecmp($up['name'], $selectedPartyParam) === 0) {
            $selectedUnified = $up;
            break;
        }
    }
} elseif ($selectedKey !== '') {
    if ($mode === 'patient') {
        foreach ($patientKhatas as $k) {
            if ($k['key'] === $selectedKey) {
                $selectedKhata = $k;
                break;
            }
        }
    } elseif ($mode === 'buyer') {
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

$buildReceivableTimeline = static function (array $invoices, string $mode, bool $includePatient, array $recVouchers = []): array {
    $timeline = [];
    if (empty($invoices) && empty($recVouchers)) {
        return $timeline;
    }
    $invById = [];
    foreach ($invoices as $inv) {
        $invById[(int)$inv['invoice_id']] = $inv;
    }
    $invIds = array_keys($invById);
    $payRows = [];
    if (!empty($invIds)) {
        $ph = implode(',', array_fill(0, count($invIds), '?'));
        $payRows = db_fetch_all(
            "SELECT p.*, inv.invoice_number, inv.issue_id AS inv_issue_id
             FROM payments p
             INNER JOIN invoices inv ON inv.id = p.invoice_id
             WHERE p.invoice_id IN ({$ph}) AND p.status = 'Completed'
             ORDER BY p.payment_date ASC, p.id ASC",
            $invIds
        );
    }
    $sameDayPaidByInv = [];
    $sameDayRcptsByInv = [];
    $sameDayMethodsByInv = [];
    $laterPayRows = [];
    foreach ($payRows as $pr) {
        $iid = (int)$pr['invoice_id'];
        $invRow = $invById[$iid] ?? null;
        if ($invRow && empty($pr['is_refund']) && $pr['payment_date'] === $invRow['invoice_date']) {
            $sameDayPaidByInv[$iid] = ($sameDayPaidByInv[$iid] ?? 0.0) + (float)$pr['amount'];
            $sameDayRcptsByInv[$iid][] = (string)$pr['receipt_number'];
            $sameDayMethodsByInv[$iid][] = (string)$pr['payment_method'];
        } else {
            $laterPayRows[] = $pr;
        }
    }
    foreach ($invoices as $inv) {
        $iid = (int)$inv['invoice_id'];
        $samePaid = round($sameDayPaidByInv[$iid] ?? 0.0, 2);
        $methodsTxt = !empty($sameDayMethodsByInv[$iid]) ? implode('/', array_unique($sameDayMethodsByInv[$iid])) : '';
        $timeline[] = [
            'sort_date' => $inv['invoice_date'],
            'sort_type' => 1,
            'sort_id' => $iid,
            'date' => $inv['invoice_date'],
            'ref' => $inv['invoice_number'],
            'voucher' => $inv['voucher_number'] ?? '',
            'invoice_id' => $iid,
            'issue_id' => (int)($inv['issue_id'] ?? 0),
            'same_day_rcpt' => !empty($sameDayRcptsByInv[$iid]) ? implode(', ', $sameDayRcptsByInv[$iid]) : '',
            'same_day_method' => $methodsTxt,
            'is_payment_row' => false,
            'is_ledger_voucher' => false,
            'voucher_id' => 0,
            'particulars' => ($includePatient && !empty($inv['patient_name']) ? $inv['patient_name'] . ' — ' : '')
                . (bbms_format_bags_list($inv['bags_list'] ?? '') ?: ($inv['notes'] ?: 'Blood Issue / Bill')),
            'notes' => (string)($inv['notes'] ?? ''),
            'paid_amount' => (float)($inv['paid_amount'] ?? 0),
            'debit' => (float)$inv['total_amount'],
            'credit' => $samePaid,
            'status' => $inv['status'],
        ];
    }
    foreach ($laterPayRows as $pr) {
        $isRef = !empty($pr['is_refund']);
        $timeline[] = [
            'sort_date' => $pr['payment_date'],
            'sort_type' => 2,
            'sort_id' => (int)$pr['id'],
            'date' => $pr['payment_date'],
            'ref' => $pr['receipt_number'],
            'voucher' => $pr['invoice_number'],
            'invoice_id' => (int)($pr['invoice_id'] ?? 0),
            'issue_id' => (int)($pr['inv_issue_id'] ?? 0),
            'same_day_rcpt' => '',
            'same_day_method' => (string)$pr['payment_method'],
            'is_payment_row' => true,
            'is_ledger_voucher' => false,
            'voucher_id' => 0,
            'particulars' => "Payment ({$pr['payment_method']})" . ($pr['reference_no'] ? " [Ref: {$pr['reference_no']}]" : '') . ($pr['notes'] ? " — {$pr['notes']}" : ''),
            'debit' => $isRef ? (float)$pr['amount'] : 0.0,
            'credit' => $isRef ? 0.0 : (float)$pr['amount'],
            'status' => $isRef ? 'Refund' : 'Received',
        ];
    }
    foreach ($recVouchers as $rv) {
        $timeline[] = [
            'sort_date' => (string)$rv['voucher_date'],
            'sort_type' => 3,
            'sort_id' => (int)$rv['id'],
            'date' => (string)$rv['voucher_date'],
            'ref' => (string)$rv['voucher_code'],
            'voucher' => '',
            'invoice_id' => 0,
            'issue_id' => 0,
            'same_day_rcpt' => '',
            'same_day_method' => (string)$rv['payment_method'],
            'is_payment_row' => true,
            'is_ledger_voucher' => true,
            'voucher_id' => (int)$rv['id'],
            'particulars' => "Receipt Voucher ({$rv['payment_method']})" . (!empty($rv['reference_no']) ? " [Ref: {$rv['reference_no']}]" : '') . (!empty($rv['notes']) ? " — {$rv['notes']}" : ''),
            'debit' => 0.0,
            'credit' => (float)$rv['amount'],
            'status' => 'Received',
        ];
    }
    usort($timeline, static function (array $a, array $b): int {
        return strcmp($a['sort_date'], $b['sort_date'])
            ?: ($a['sort_type'] <=> $b['sort_type'])
            ?: ($a['sort_id'] <=> $b['sort_id']);
    });
    return $timeline;
};

$buildPayableTimeline = static function (array $expenses, array $payVouchers = []): array {
    $timeline = [];
    foreach ($expenses as $ex) {
        $isDue = stripos((string)$ex['payment_method'], 'Due') !== false;
        $amt = (float)$ex['amount'];
        $timeline[] = [
            'sort_date' => (string)$ex['expense_date'],
            'sort_type' => 1,
            'sort_id' => (int)$ex['id'],
            'date' => (string)$ex['expense_date'],
            'code' => (string)$ex['expense_code'],
            'is_voucher' => false,
            'is_due' => $isDue,
            'expense' => $ex,
            'voucher_id' => 0,
            'description' => (string)$ex['description'],
            'method' => (string)$ex['payment_method'],
            'debit' => $amt,
            'credit' => $isDue ? 0.0 : $amt,
        ];
    }
    foreach ($payVouchers as $pv) {
        $timeline[] = [
            'sort_date' => (string)$pv['voucher_date'],
            'sort_type' => 2,
            'sort_id' => (int)$pv['id'],
            'date' => (string)$pv['voucher_date'],
            'code' => (string)$pv['voucher_code'],
            'is_voucher' => true,
            'is_due' => false,
            'expense' => null,
            'voucher_id' => (int)$pv['id'],
            'description' => "Payment Voucher ({$pv['payment_method']})" . (!empty($pv['reference_no']) ? " [Ref: {$pv['reference_no']}]" : '') . (!empty($pv['notes']) ? " — {$pv['notes']}" : ''),
            'method' => (string)$pv['payment_method'],
            'debit' => 0.0,
            'credit' => (float)$pv['amount'],
        ];
    }
    usort($timeline, static function (array $a, array $b): int {
        return strcmp($a['sort_date'], $b['sort_date'])
            ?: ($a['sort_type'] <=> $b['sort_type'])
            ?: ($a['sort_id'] <=> $b['sort_id']);
    });
    return $timeline;
};

$payableTimeline = [];
if ($selectedUnified !== null) {
    $ledgerTimeline = $buildReceivableTimeline($selectedUnified['invoices'], $mode, true, $selectedUnified['rec_vouchers'] ?? []);
    $payableTimeline = $buildPayableTimeline($selectedUnified['expenses'], $selectedUnified['pay_vouchers'] ?? []);
} elseif ($selectedKhata !== null) {
    $ledgerTimeline = $buildReceivableTimeline($selectedKhata['invoices'], $mode, ($mode === 'hospital'), $selectedKhata['vouchers'] ?? []);
} elseif ($selectedSupplier !== null) {
    $payableTimeline = $buildPayableTimeline($selectedSupplier['expenses'], $selectedSupplier['vouchers'] ?? []);
}

$page_title = $isPatientScope ? 'Patient Khata (مریض کھاتہ)' : 'Party Khata (پارٹی کھاتہ)';
$page_subtitle = $isPatientScope
    ? 'مریض کھاتہ (رجسٹرڈ مریض، بل، کراس میچ اور بقایا وصولی) — View all patients, open any Patient Khata, add manual entry, or collect due payments'
    : 'پارٹی کھاتہ (ہسپتال و سپلائر پارٹیز، لینے اور دینے والا حساب) — View all Hospital & Supplier parties, search any party for Receivable & Payable, and add/collect Khata';
$breadcrumbs = [
    ['label' => 'Due Payments', 'url' => url('pages/simple_reports.php?tab=due')],
    ['label' => $isPatientScope ? 'Patient Khata' : 'Party Khata'],
];
include __DIR__ . '/../includes/layout_start.php';
?>
<style>
.pl-pane-card { cursor: pointer; transition: transform .12s ease, box-shadow .12s ease, opacity .12s ease; }
.pl-pane-card:hover { transform: translateY(-1px); box-shadow: 0 3px 10px rgba(0,0,0,0.08); }
.pl-pane-card.is-active { box-shadow: 0 0 0 2px currentColor; }
.pl-pane-card:not(.is-active) { opacity: 0.82; }
</style>

<?php
$isDetailView = ($selectedUnified !== null || $selectedKhata !== null || $selectedSupplier !== null);
if (!$isDetailView):
?>
<?php if ($isPatientScope): ?>
<?php
// Top summary is rendered cleanly inside the 2-column Patient Khata layout below
?>
<?php else: ?>
<div class="row g-2 mb-3 bbms-no-print">
    <div class="col-md-4">
        <div class="bbms-stat-card py-2 px-3 border-start border-4 khata-rec-border">
            <div class="small fw-bold khata-rec"><i class="bi bi-arrow-down-left-circle me-1"></i>PARTY RECEIVABLE KHATA (لینے ہیں)</div>
            <div class="fs-4 fw-bold khata-rec"><?= format_money($totalReceivableAll) ?> <span class="fs-6 text-muted fw-normal">(<?= $dueBuyerCount ?> open)</span></div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="bbms-stat-card py-2 px-3 border-start border-4 khata-pay-border">
            <div class="small fw-bold khata-pay"><i class="bi bi-arrow-up-right-circle me-1"></i>TOTAL PAYABLE KHATA (دینے ہیں)</div>
            <div class="fs-4 fw-bold khata-pay"><?= format_money($totalPayableAll) ?></div>
        </div>
    </div>
    <div class="col-md-4 d-flex align-items-center justify-content-md-end flex-wrap gap-2">
        <a href="<?= e(url('pages/bulk_sale.php')) ?>" class="btn btn-sm btn-blood"><i class="bi bi-truck me-1"></i>Bulk Stock Out</a>
        <a href="<?= e(url('pages/party_ledger.php?mode=patient')) ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-person-vcard me-1"></i>Patient Khata (مریض کھاتہ)</a>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($selectedUnified !== null):
    $recCollectMode = $selectedUnified['hospital_key'] !== '' ? 'hospital' : 'buyer';
    $recCollectKey = $selectedUnified['hospital_key'] !== '' ? $selectedUnified['hospital_key'] : $selectedUnified['buyer_key'];
    $backUnifiedMode = ($mode === 'party') ? 'party' : 'all';
    $rawPane = (string)($_GET['pane'] ?? '');
    if (in_array($rawPane, ['rec', 'pay', 'all'], true)) {
        $activePane = $rawPane;
    } elseif ($selectedUnified['payable_due'] > 0.009 && $selectedUnified['receivable_due'] <= 0.009) {
        $activePane = 'pay';
    } else {
        $activePane = 'rec';
    }
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2 bbms-no-print">
    <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($backUnifiedMode))) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to Party List</a>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($selectedUnified['hospital_id'] > 0): ?>
        <a href="<?= e(url('pages/bulk_sale.php?mode=existing&party=' . urlencode('H:' . (int)$selectedUnified['hospital_id']))) ?>" class="btn btn-sm btn-blood"><i class="bi bi-truck me-1"></i>Supply / Sale to Party</a>
        <?php endif; ?>
        <?php if ($selectedUnified['receivable_due'] <= 0.009 && $selectedUnified['payable_due'] <= 0.009 && has_any_perm(['issues.issue', 'hospitals.create', 'finance.create', 'finance.approve'])): ?>
        <form method="post" class="d-inline" onsubmit="return confirm('Delete zero-balance Party Khata for <?= e(addslashes($selectedUnified['name'])) ?>? Historical bills, patient records & shift cash will stay safe.');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete_party_khata">
            <input type="hidden" name="party_name" value="<?= e($selectedUnified['name']) ?>">
            <input type="hidden" name="hospital_id" value="<?= (int)$selectedUnified['hospital_id'] ?>">
            <input type="hidden" name="return_mode" value="<?= e($backUnifiedMode) ?>">
            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Delete Khata (PKR 0)</button>
        </form>
        <?php endif; ?>
        <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer me-1"></i>Print Combined Khata</button>
    </div>
</div>

<!-- PARTY HEADER & SIDE-BY-SIDE CLICKABLE KHATA TABS (LEFT = RECEIVABLE RED | RIGHT = PAYABLE PURPLE) -->
<div class="bbms-card p-3 mb-3 border border-dark-subtle">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pb-2 mb-3 border-bottom">
        <div>
            <div class="small fw-bold text-uppercase text-muted" style="font-size:0.7rem;">Party Khata Account (پارٹی کھاتہ)</div>
            <h2 class="h3 fw-bold mb-0"><?= e($selectedUnified['name']) ?></h2>
        </div>
        <div class="small text-muted text-md-end">
            <?php if ($selectedUnified['phone'] !== ''): ?><span class="me-2 fw-semibold text-dark"><i class="bi bi-telephone"></i> <?= e($selectedUnified['phone']) ?></span><?php endif; ?>
            <?php foreach ($selectedUnified['categories'] as $cat): ?>
                <span class="badge bg-light text-dark border me-1"><?= e($cat) ?></span>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="row g-2 text-center bbms-no-print" id="plSideTabs">
        <div class="col-12 col-md-5">
            <div class="p-2 rounded border border-2 khata-rec-bg khata-rec-border pl-pane-card <?= $activePane === 'rec' ? 'is-active' : '' ?>" data-pane-target="rec" role="button" tabindex="0">
                <div class="khata-rec fw-bold small"><i class="bi bi-arrow-down-left-circle-fill me-1"></i>Receivable — لینے ہیں</div>
                <div class="fw-bold khata-rec fs-4"><?= format_money($selectedUnified['receivable_due']) ?></div>
                <div class="khata-rec" style="font-size:0.72rem;"><?= count($selectedUnified['invoices']) ?> Bill(s) &bull; Click to open</div>
            </div>
        </div>
        <div class="col-12 col-md-5">
            <div class="p-2 rounded border border-2 khata-pay-bg khata-pay-border pl-pane-card <?= $activePane === 'pay' ? 'is-active' : '' ?>" data-pane-target="pay" role="button" tabindex="0">
                <div class="khata-pay fw-bold small"><i class="bi bi-arrow-up-right-circle-fill me-1"></i>Payable — دینے ہیں</div>
                <div class="fw-bold khata-pay fs-4"><?= format_money($selectedUnified['payable_due']) ?></div>
                <div class="khata-pay" style="font-size:0.72rem;"><?= count($selectedUnified['expenses']) ?> Entry(s) &bull; Click to open</div>
            </div>
        </div>
        <div class="col-12 col-md-2">
            <div class="p-2 rounded bg-light border border-2 border-dark-subtle h-100 d-flex flex-column justify-content-center pl-pane-card <?= $activePane === 'all' ? 'is-active' : '' ?>" data-pane-target="all" role="button" tabindex="0">
                <div class="text-dark fw-bold" style="font-size:0.72rem;">Net / Both</div>
                <div class="fw-bold fs-6 <?= $selectedUnified['net_balance'] >= 0 ? 'khata-rec' : 'khata-pay' ?>">
                    <?= format_money(abs($selectedUnified['net_balance'])) ?>
                </div>
                <div class="<?= $selectedUnified['net_balance'] >= 0 ? 'khata-rec' : 'khata-pay' ?>" style="font-size:0.68rem;">
                    <?= $selectedUnified['net_balance'] >= 0 ? '(Net Rec) &bull; Show Both' : '(Net Pay) &bull; Show Both' ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php $partyActivity = bbms_get_party_complete_activity_history($selectedUnified['name'], (int)$selectedUnified['hospital_id'], (string)$selectedUnified['buyer_key']); ?>

<!-- ACTION BUTTONS TO OPEN ADD KHATA ENTRY & COMPLETE LIVE ACTIVITY HISTORY -->
<div class="row g-2 mb-3 bbms-no-print">
    <div class="col-6">
        <button type="button" class="btn btn-sm btn-outline-dark w-100 fw-semibold py-2 d-flex justify-content-between align-items-center" id="btnToggleAddKhata">
            <span><i class="bi bi-plus-circle me-1"></i>Add Khata Entry (لینے / دینے کا اندراج)</span>
            <i class="bi bi-chevron-down small"></i>
        </button>
    </div>
    <div class="col-6">
        <button type="button" class="btn btn-sm btn-outline-primary w-100 fw-semibold py-2 d-flex justify-content-between align-items-center" id="btnTogglePartyHistory">
            <span><i class="bi bi-activity me-1"></i>Complete Live Activity History (<?= count($partyActivity) ?> Events)</span>
            <i class="bi bi-chevron-down small"></i>
        </button>
    </div>
</div>

<!-- COLLAPSIBLE: QUICK ADD MANUAL RECEIVABLE / PAYABLE FOR THIS PARTY -->
<div class="bbms-card p-3 mb-3 border border-info-subtle bbms-no-print d-none" id="plAddKhataPanel">
    <form method="post" class="row g-2 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_manual_khata">
        <input type="hidden" name="return_mode" value="<?= e($backUnifiedMode) ?>">
        <input type="hidden" name="party_name" value="<?= e($selectedUnified['name']) ?>">
        <input type="hidden" name="party_phone" value="<?= e($selectedUnified['phone']) ?>">
        <div class="col-md-3">
            <label class="form-label small fw-bold mb-1">Add Khata Entry (لینے / دینے کا اندراج)</label>
            <select name="entry_type" id="plKhataEntryType" class="form-select form-select-sm" data-no-search="1">
                <option value="receivable">Receivable — لینے ہیں (+)</option>
                <option value="payable">Payable — دینے ہیں (-)</option>
                <option value="note">Note Only — صرف یادداشت / پیغام (PKR 0)</option>
            </select>
        </div>
        <div class="col-md-2" id="plKhataEntryAmtWrap">
            <label class="form-label small fw-semibold mb-1">Amount (PKR)</label>
            <input type="number" step="0.01" min="0" name="amount" id="plKhataEntryAmt" class="form-control form-control-sm" placeholder="e.g. 5000" required>
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold mb-1">Date (DD/MM/YYYY)</label>
            <input type="text" name="entry_date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y')) ?>" required>
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">Description / Note</label>
            <input type="text" name="description" id="plKhataEntryDesc" class="form-control form-control-sm" placeholder="Reason / Opening balance / Note">
        </div>
        <div class="col-md-2">
            <button type="submit" class="btn btn-sm btn-dark w-100 fw-semibold"><i class="bi bi-plus-circle me-1"></i>Add Entry</button>
        </div>
    </form>
</div>

<!-- COLLAPSIBLE: COMPLETE PARTY LIVE ACTIVITY HISTORY -->
<div class="bbms-card mb-3 d-none" id="plPaneHistory">
    <div class="bbms-card-header bg-light fw-bold">
        <span><i class="bi bi-activity text-primary me-2"></i>Complete Party Live Activity History (مکمل پارٹی ہسٹری &mdash; <?= count($partyActivity) ?> Events)</span>
        <span class="text-muted small">All Cash Purchases, Due Purchases, Pending Stock, Sales, Payments &amp; Corrections</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small" data-sortable="1">
            <thead class="table-light">
                <tr>
                    <th>Date / Time</th>
                    <th>Activity Type</th>
                    <th>Ref #</th>
                    <th>Details (تفصیل)</th>
                    <th class="text-end">Amount</th>
                    <th>Staff</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($partyActivity as $pa): ?>
                <tr>
                    <td class="text-nowrap text-muted"><?= e(format_datetime($pa['sort_dt'])) ?></td>
                    <td><span class="badge <?= e($pa['badge_cls']) ?>"><?= e($pa['type']) ?></span></td>
                    <td>
                        <code><?= e($pa['ref']) ?></code>
                        <?php if (!empty($pa['bill_url'])): ?>
                        <div class="bbms-no-print" style="font-size:0.7rem;">
                            <a href="<?= e(url($pa['bill_url'])) ?>" class="text-decoration-none fw-semibold"><i class="bi bi-receipt"></i> Bill</a>
                        </div>
                        <?php endif; ?>
                    </td>
                    <td><?= e($pa['details']) ?></td>
                    <td class="text-end fw-bold"><?= $pa['amount'] > 0 ? format_money($pa['amount']) : '<span class="text-muted">—</span>' ?></td>
                    <td class="text-muted"><?= e($pa['staff']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($partyActivity)): ?>
                <tr><td colspan="6" class="text-center text-muted py-3">No activity recorded for this party yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- COMBINED CHRONOLOGICAL STATEMENT (BOTH RECEIVABLE + PAYABLE, DATE-WISE NET RUNNING) -->
<?php
$combinedTimeline = [];
foreach ($ledgerTimeline as $lr) {
    $netDelta = round((float)$lr['debit'] - (float)$lr['credit'], 2);
    $combinedTimeline[] = [
        'sort_date' => (string)$lr['date'],
        'sort_order' => 1,
        'sort_id' => (int)($lr['sort_id'] ?? 0),
        'date' => (string)$lr['date'],
        'side' => !empty($lr['is_payment_row']) ? 'Recv Payment' : 'Receivable',
        'badge_cls' => !empty($lr['is_payment_row']) ? 'bg-success-subtle text-success' : 'khata-rec-bg border',
        'ref' => (string)$lr['ref'],
        'desc' => (string)$lr['particulars'],
        'rec_amt' => $netDelta > 0 ? $netDelta : 0.0,
        'pay_amt' => $netDelta < 0 ? abs($netDelta) : 0.0,
        'net_delta' => $netDelta,
    ];
}
foreach ($payableTimeline as $pr) {
    $payDelta = round((float)$pr['credit'] - (float)$pr['debit'], 2);
    $combinedTimeline[] = [
        'sort_date' => (string)$pr['date'],
        'sort_order' => 2,
        'sort_id' => (int)($pr['sort_id'] ?? 0),
        'date' => (string)$pr['date'],
        'side' => !empty($pr['is_voucher']) ? 'Pay Voucher' : 'Payable',
        'badge_cls' => !empty($pr['is_voucher']) ? 'bg-success-subtle text-success' : 'khata-pay-bg border',
        'ref' => (string)$pr['code'],
        'desc' => (string)$pr['description'],
        'rec_amt' => $payDelta > 0 ? $payDelta : 0.0,
        'pay_amt' => $payDelta < 0 ? abs($payDelta) : 0.0,
        'net_delta' => $payDelta,
    ];
}
usort($combinedTimeline, static fn(array $a, array $b): int => strcmp($a['sort_date'], $b['sort_date']) ?: ($a['sort_order'] <=> $b['sort_order']) ?: ($a['sort_id'] <=> $b['sort_id']));
?>
<div class="bbms-card mb-3 border border-dark-subtle <?= ($activePane === 'all') ? '' : 'd-none' ?>" id="plPaneCombined">
    <div class="bbms-card-header bg-dark text-white fw-bold">
        <span><i class="bi bi-journal-bookmark-fill me-2"></i>Combined Khata Statement — لینے اور دینے کا مشترکہ حساب (<?= count($combinedTimeline) ?> Entries)</span>
        <span class="badge bg-light text-dark">Net: <?= format_money(abs((float)$selectedUnified['net_balance'])) ?> <?= $selectedUnified['net_balance'] > 0.009 ? '(Recv)' : ($selectedUnified['net_balance'] < -0.009 ? '(Pay)' : '(Clear)') ?></span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Code / Ref</th>
                    <th>Description (تفصیل)</th>
                    <th class="text-end khata-rec">Dr / لینے (+)</th>
                    <th class="text-end khata-pay">Cr / دینے (-)</th>
                    <th class="text-end">Net Balance</th>
                </tr>
            </thead>
            <tbody>
                <?php $cRun = 0.0; foreach ($combinedTimeline as $ct):
                    $cRun = round($cRun + $ct['net_delta'], 2);
                ?>
                <tr>
                    <td class="text-nowrap fw-semibold"><?= e(format_date($ct['date'])) ?></td>
                    <td><span class="badge <?= e($ct['badge_cls']) ?>"><?= e($ct['side']) ?></span></td>
                    <td><code><?= e($ct['ref']) ?></code></td>
                    <td><?= e($ct['desc']) ?></td>
                    <td class="text-end fw-semibold khata-rec"><?= $ct['rec_amt'] > 0 ? format_money($ct['rec_amt']) : '—' ?></td>
                    <td class="text-end fw-semibold khata-pay"><?= $ct['pay_amt'] > 0 ? format_money($ct['pay_amt']) : '—' ?></td>
                    <td class="text-end fw-bold <?= $cRun > 0.009 ? 'khata-rec' : ($cRun < -0.009 ? 'khata-pay' : 'text-success') ?>">
                        <?= format_money(abs($cRun)) ?> <?= $cRun > 0.009 ? '<small>(لینے)</small>' : ($cRun < -0.009 ? '<small>(دینے)</small>' : '') ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($combinedTimeline)): ?><tr><td colspan="7" class="text-center text-muted py-3">No combined entries yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- SECTION A: RECEIVABLE KHATA (CHRONOLOGICAL DATE-WISE STATEMENT) -->
<div class="bbms-card mb-3 border khata-rec-border <?= ($activePane === 'pay') ? 'd-none' : '' ?>" id="plPaneRec">
    <div class="bbms-card-header khata-rec-bg fw-bold">
        <span><i class="bi bi-arrow-down-left-circle-fill me-2"></i>RECEIVABLE KHATA — لینے ہیں (<?= count($selectedUnified['invoices']) ?> Bills &bull; Chronological Statement)</span>
        <span class="badge khata-rec-badge">Due: <?= format_money($selectedUnified['receivable_due']) ?></span>
    </div>
    <?php if ($selectedUnified['receivable_due'] > 0.009 && $recCollectKey !== '' && has_any_perm(['finance.create', 'issues.issue'])): ?>
    <div class="p-3 border-bottom bg-light bbms-no-print">
        <form method="post" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="collect_khata_lumpsum">
            <input type="hidden" name="mode" value="<?= e($recCollectMode) ?>">
            <input type="hidden" name="party_key" value="<?= e($recCollectKey) ?>">
            <input type="hidden" name="return_party" value="<?= e($selectedUnified['name']) ?>">
            <input type="hidden" name="return_mode" value="<?= e($backUnifiedMode) ?>">
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Receive (PKR)</label>
                <input type="number" step="0.01" min="0.01" max="<?= e(number_format($selectedUnified['receivable_due'], 2, '.', '')) ?>" name="pay_amount" class="form-control form-control-sm fw-bold" value="<?= e(number_format($selectedUnified['receivable_due'], 2, '.', '')) ?>" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Method</label>
                <select name="payment_method" class="form-select form-select-sm" data-no-search="1">
                    <?php foreach ($cashMethods as $cm): ?><option value="<?= e($cm['item_label']) ?>"><?= e($cm['item_label']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Date</label>
                <input type="text" name="payment_date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y')) ?>" required>
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-semibold mb-1">Note / Ref</label>
                <input type="text" name="notes" class="form-control form-control-sm" placeholder="Optional note">
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-sm btn-danger w-100 fw-semibold">Collect Payment</button>
            </div>
        </form>
    </div>
    <?php endif; ?>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small" id="plRecLedgerTable">
            <thead class="table-light">
                <tr>
                    <th>Date</th>
                    <th>Ref / Invoice / Receipt</th>
                    <th>Particulars (بل اور وصولی کی تاریخ وائز تفصیل)</th>
                    <th class="text-center bbms-no-print">Return</th>
                    <th class="text-end">Bill / Debit (+)</th>
                    <th class="text-end text-success">Received (-)</th>
                    <th class="text-end khata-rec">Running Balance (لینے ہیں)</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $uRunning = 0.0;
                foreach ($ledgerTimeline as $tRow):
                    $uRunning = round($uRunning + $tRow['debit'] - $tRow['credit'], 2);
                    $isRecPayRow = !empty($tRow['is_payment_row']);
                ?>
                <tr class="<?= $isRecPayRow ? 'table-success bg-opacity-10' : '' ?>">
                    <td class="text-nowrap">
                        <div class="fw-semibold"><?= e(format_date($tRow['date'])) ?></div>
                        <div class="d-flex gap-2 align-items-center bbms-no-print" style="font-size:0.7rem;">
                            <a href="<?= e(url('pages/shift_sheet.php?date=' . urlencode($tRow['date']))) ?>" class="text-muted text-decoration-none" title="Check this date's Shift Register Sheet"><i class="bi bi-calendar2-check"></i> Sheet</a>
                            <?php if (!empty($tRow['issue_id']) && (int)$tRow['issue_id'] > 0): ?>
                            <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$tRow['issue_id'])) ?>" class="khata-rec text-decoration-none fw-semibold" title="Open Printable Bill"><i class="bi bi-receipt"></i> Bill</a>
                            <?php elseif (!empty($tRow['invoice_id']) && (int)$tRow['invoice_id'] > 0): ?>
                            <a href="<?= e(url('pages/issue_bill.php?invoice_id=' . (int)$tRow['invoice_id'])) ?>" class="khata-rec text-decoration-none fw-semibold" title="Open Printable Bill"><i class="bi bi-receipt"></i> Bill</a>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td>
                        <code><?= e($tRow['ref']) ?></code>
                        <?php if (!empty($tRow['same_day_rcpt'])): ?>
                        <div class="text-muted" style="font-size:0.7rem;"><?= e($tRow['same_day_rcpt']) ?><?= !empty($tRow['same_day_method']) ? ' (' . e($tRow['same_day_method']) . ')' : '' ?></div>
                        <?php endif; ?>
                        <?php if (!$isRecPayRow && $tRow['voucher'] !== '' && $tRow['issue_id'] > 0): ?>
                        <div class="d-flex gap-2 align-items-center bbms-no-print" style="font-size:0.72rem;">
                            <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$tRow['issue_id'])) ?>" class="text-decoration-none"><i class="bi bi-receipt"></i> Bill</a>
                            <a href="<?= e(url('pages/issue_report.php?id=' . (int)$tRow['issue_id'])) ?>" class="text-decoration-none khata-rec"><?= e($tRow['voucher']) ?></a>
                        </div>
                        <?php elseif ($tRow['voucher'] !== ''): ?>
                        <div class="text-muted" style="font-size:0.7rem;">
                            Against: <?= e($tRow['voucher']) ?>
                            <?php if (!empty($tRow['issue_id']) && $tRow['issue_id'] > 0): ?>
                            &bull; <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$tRow['issue_id'])) ?>" class="text-decoration-none bbms-no-print"><i class="bi bi-receipt"></i> Bill</a>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php $isKhataNote = !$isRecPayRow && strpos((string)($tRow['notes'] ?? ''), '[Khata Note]') === 0; ?>
                        <?php if ($isRecPayRow): ?>
                            <span class="badge bg-success-subtle text-success me-1">Payment Received</span>
                        <?php elseif ($isKhataNote): ?>
                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle me-1">Note / یادداشت</span>
                        <?php else: ?>
                            <?= status_badge($tRow['status']) ?>
                        <?php endif; ?>
                        <span class="ms-1"><?= e($isKhataNote ? trim(substr((string)$tRow['notes'], 12)) : $tRow['particulars']) ?></span>
                    </td>
                    <td class="text-center bbms-no-print">
                        <div class="d-inline-flex gap-1 align-items-center">
                        <?php if ($isRecPayRow && !empty($tRow['is_ledger_voucher']) && is_admin() && (int)($tRow['voucher_id'] ?? 0) > 0): ?>
                        <form method="post" class="d-inline" onsubmit="return confirm('Reverse receipt voucher <?= e($tRow['ref']) ?> (<?= e(format_money($tRow['credit'])) ?>)?\nKhata due balance will be restored.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="void_ledger_voucher">
                            <input type="hidden" name="voucher_id" value="<?= (int)$tRow['voucher_id'] ?>">
                            <input type="hidden" name="return_party" value="<?= e($selectedUnified['name']) ?>">
                            <input type="hidden" name="return_mode" value="<?= e($backUnifiedMode) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2 text-nowrap" title="Reverse receipt voucher"><i class="bi bi-arrow-counterclockwise me-1"></i>Reverse</button>
                        </form>
                        <?php elseif ($isRecPayRow && is_admin() && (int)($tRow['sort_id'] ?? 0) > 0): ?>
                        <form method="post" class="d-inline" onsubmit="return confirm('Reverse receipt <?= e($tRow['ref']) ?> (<?= e(format_money($tRow['credit'])) ?>)?\nInvoice due balance will be restored.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="void_payment_receipt">
                            <input type="hidden" name="payment_id" value="<?= (int)$tRow['sort_id'] ?>">
                            <input type="hidden" name="return_party" value="<?= e($selectedUnified['name']) ?>">
                            <input type="hidden" name="return_mode" value="<?= e($backUnifiedMode) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2 text-nowrap" title="Reverse accidental payment receipt"><i class="bi bi-arrow-counterclockwise me-1"></i>Reverse</button>
                        </form>
                        <?php else: ?>
                            <?php if (!$isRecPayRow && $tRow['voucher'] !== '' && $tRow['issue_id'] > 0 && has_any_perm(['issues.issue', 'returns.create', 'inventory.create', 'finance.create'])): ?>
                            <?= bbms_render_return_issue_form(
                                (int)$tRow['issue_id'],
                                (string)$selectedUnified['name'],
                                '<input type="hidden" name="return_party" value="' . e($selectedUnified['name']) . '"><input type="hidden" name="return_mode" value="' . e($backUnifiedMode) . '">',
                                'btn btn-sm btn-outline-danger py-0 px-2 text-nowrap',
                                'Return'
                            ) ?>
                            <?php endif; ?>
                            <?php if (!$isRecPayRow && (int)($tRow['invoice_id'] ?? 0) > 0 && has_any_perm(['issues.issue', 'hospitals.create', 'finance.create', 'finance.approve'])): ?>
                            <button type="button"
                                class="btn btn-sm btn-outline-dark py-0 px-2 text-nowrap pl-btn-edit-rec"
                                data-id="<?= (int)$tRow['invoice_id'] ?>"
                                data-code="<?= e($tRow['ref']) ?>"
                                data-date="<?= e(format_date($tRow['date'])) ?>"
                                data-amount="<?= number_format((float)$tRow['debit'], 2, '.', '') ?>"
                                data-paid="<?= number_format((float)($tRow['paid_amount'] ?? 0), 2, '.', '') ?>"
                                data-notes="<?= e($isKhataNote ? trim(substr((string)$tRow['notes'], 12)) : ($tRow['notes'] ?: $tRow['particulars'])) ?>"
                                data-has-issue="<?= ((int)($tRow['issue_id'] ?? 0) > 0) ? '1' : '0' ?>"
                                data-return-party="<?= e($selectedUnified['name']) ?>"
                                data-return-mode="<?= e($backUnifiedMode) ?>"
                                title="Edit or Delete Receivable Entry">
                                <i class="bi bi-pencil-square me-1"></i>Edit
                            </button>
                            <?php endif; ?>
                        <?php endif; ?>
                        </div>
                    </td>
                    <td class="text-end fw-semibold"><?= $tRow['debit'] > 0 ? format_money($tRow['debit']) : '—' ?></td>
                    <td class="text-end fw-bold text-success"><?= $tRow['credit'] > 0 ? format_money($tRow['credit']) : '—' ?></td>
                    <td class="text-end fw-bold <?= $uRunning > 0.009 ? 'khata-rec' : 'text-success' ?>"><?= format_money($uRunning) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($ledgerTimeline)): ?><tr><td colspan="7" class="text-center text-muted py-3">No receivable entries for this party.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- SECTION B: PAYABLE KHATA (CHRONOLOGICAL FIXED BILLS + SEPARATE PAYMENT VOUCHERS) -->
<div class="bbms-card border khata-pay-border <?= ($activePane === 'rec') ? 'd-none' : '' ?>" id="plPanePay">
    <div class="bbms-card-header khata-pay-bg fw-bold">
        <span><i class="bi bi-arrow-up-right-circle-fill me-2"></i>PAYABLE KHATA — دینے ہیں (<?= count($selectedUnified['expenses']) ?> Bills &bull; <?= count($selectedUnified['pay_vouchers'] ?? []) ?> Vouchers)</span>
        <span class="badge khata-pay-badge">Due: <?= format_money($selectedUnified['payable_due']) ?></span>
    </div>
    <?php if ($selectedUnified['payable_due'] > 0.009 && $selectedUnified['supplier_key'] !== '' && has_any_perm(['finance.approve', 'inventory.create'])): ?>
    <div class="p-3 border-bottom bg-light bbms-no-print">
        <form method="post" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="record_supplier_payment_voucher">
            <input type="hidden" name="party_key" value="<?= e($selectedUnified['supplier_key']) ?>">
            <input type="hidden" name="return_party" value="<?= e($selectedUnified['name']) ?>">
            <input type="hidden" name="return_mode" value="<?= e($backUnifiedMode) ?>">
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Pay Amount (PKR)</label>
                <input type="number" step="0.01" min="0.01" max="<?= e(number_format($selectedUnified['payable_due'], 2, '.', '')) ?>" name="pay_amount" class="form-control form-control-sm fw-bold" value="<?= e(number_format($selectedUnified['payable_due'], 2, '.', '')) ?>" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Method</label>
                <select name="payment_method" class="form-select form-select-sm" data-no-search="1">
                    <?php foreach ($cashMethods as $cm): ?><option value="<?= e($cm['item_label']) ?>"><?= e($cm['item_label']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1">Date</label>
                <input type="text" name="payment_date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y')) ?>" required>
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-semibold mb-1">Note / Ref</label>
                <input type="text" name="pay_note" class="form-control form-control-sm" placeholder="e.g. Sent cash / online transfer">
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-sm btn-khata-pay w-100 fw-semibold">Pay Voucher</button>
            </div>
        </form>
    </div>
    <?php endif; ?>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
                <tr>
                    <th>Date</th>
                    <th>Code / Voucher</th>
                    <th>Description (بل اور ادائیگی کی تاریخ وائز تفصیل)</th>
                    <th>Method</th>
                    <th class="text-end">Bill / Debit (+)</th>
                    <th class="text-end text-success">Paid (-)</th>
                    <th class="text-end khata-pay">Running Balance (دینے ہیں)</th>
                    <th class="text-center bbms-no-print">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $pRunning = 0.0;
                foreach ($payableTimeline as $ptRow):
                    $pRunning = round($pRunning + $ptRow['debit'] - $ptRow['credit'], 2);
                    $isVch = !empty($ptRow['is_voucher']);
                    $ex = $ptRow['expense'];
                ?>
                <tr class="<?= $isVch ? 'table-success bg-opacity-10' : '' ?>">
                    <td class="text-nowrap">
                        <div class="fw-semibold"><?= e(format_date($ptRow['date'])) ?></div>
                        <?php if (!$isVch && $ex): ?>
                        <div class="d-flex gap-2 align-items-center bbms-no-print" style="font-size:0.7rem;">
                            <a href="<?= e(url('pages/shift_sheet.php?date=' . urlencode($ex['expense_date']))) ?>" class="text-muted text-decoration-none"><i class="bi bi-calendar2-check"></i> Sheet</a>
                            <a href="<?= e(url('pages/purchase_bill.php?id=' . (int)$ex['id'])) ?>" class="khata-pay text-decoration-none fw-semibold"><i class="bi bi-receipt"></i> Bill</a>
                        </div>
                        <?php endif; ?>
                    </td>
                    <td><code><?= e($ptRow['code']) ?></code></td>
                    <td>
                        <?php if ($isVch): ?>
                            <span class="badge bg-success-subtle text-success me-1">Payment Voucher</span>
                        <?php elseif ($ptRow['is_due']): ?>
                            <span class="badge khata-pay-bg border me-1">Due Bill</span>
                        <?php else: ?>
                            <span class="badge bg-secondary-subtle text-dark me-1">Paid Bill</span>
                        <?php endif; ?>
                        <span><?= e($ptRow['description']) ?></span>
                    </td>
                    <td><span class="badge <?= (!$isVch && $ptRow['is_due']) ? 'khata-pay-bg border' : 'bg-success-subtle text-success' ?>"><?= e($ptRow['method']) ?></span></td>
                    <td class="text-end fw-semibold"><?= $ptRow['debit'] > 0 ? format_money($ptRow['debit']) : '—' ?></td>
                    <td class="text-end fw-bold text-success"><?= $ptRow['credit'] > 0 ? format_money($ptRow['credit']) : '—' ?></td>
                    <td class="text-end fw-bold <?= $pRunning > 0.009 ? 'khata-pay' : 'text-success' ?>"><?= format_money($pRunning) ?></td>
                    <td class="bbms-no-print text-center">
                        <?php if ($isVch && is_admin() && (int)$ptRow['voucher_id'] > 0): ?>
                        <form method="post" class="d-inline" onsubmit="return confirm('Reverse payment voucher <?= e($ptRow['code']) ?> (<?= e(format_money($ptRow['credit'])) ?>)?\nSupplier due balance will be restored.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="void_ledger_voucher">
                            <input type="hidden" name="voucher_id" value="<?= (int)$ptRow['voucher_id'] ?>">
                            <input type="hidden" name="return_party" value="<?= e($selectedUnified['name']) ?>">
                            <input type="hidden" name="return_mode" value="<?= e($backUnifiedMode) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2 text-nowrap"><i class="bi bi-arrow-counterclockwise me-1"></i>Reverse</button>
                        </form>
                        <?php elseif (!$isVch && $ex && has_any_perm(['finance.approve', 'inventory.create'])): ?>
                        <button type="button"
                                class="btn btn-sm btn-outline-dark py-0 px-2 text-nowrap pl-btn-edit-exp"
                                data-id="<?= (int)$ex['id'] ?>"
                                data-code="<?= e($ex['expense_code']) ?>"
                                data-vendor="<?= e($ex['vendor_name']) ?>"
                                data-amount="<?= e(number_format((float)$ex['amount'], 2, '.', '')) ?>"
                                data-method="<?= e($ex['payment_method']) ?>"
                                data-is-due="<?= ($ptRow['is_due'] && $selectedUnified['payable_due'] > 0.009) ? '1' : '0' ?>"
                                data-party-key="<?= e($selectedUnified['supplier_key']) ?>"
                                data-return-party="<?= e($selectedUnified['name']) ?>"
                                data-return-mode="<?= e($backUnifiedMode) ?>"
                                title="Pay Voucher or Edit Entry">
                            <i class="bi bi-pencil-square me-1"></i><?= ($ptRow['is_due'] && $selectedUnified['payable_due'] > 0.009) ? 'Pay / Edit' : 'Edit' ?>
                        </button>
                        <?php else: ?>
                        <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($payableTimeline)): ?><tr><td colspan="8" class="text-center text-muted py-3">No payable entries for this party.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php elseif ($selectedKhata !== null): ?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 bbms-no-print">
    <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode))) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to List</a>
    <div class="d-flex gap-2">
        <?php if ($mode === 'hospital'): ?>
        <a href="<?= e(url('pages/bulk_sale.php?mode=existing&party=' . urlencode('H:' . (int)$selectedKhata['hospital_id']))) ?>" class="btn btn-sm btn-blood"><i class="bi bi-truck me-1"></i>Issue / Sell Blood to Hospital</a>
        <?php elseif ($isPatientScope && !empty($selectedKhata['patient_ids'])): ?>
        <a href="<?= e(url('pages/quick_issue.php?mode=existing&party=' . urlencode('P:' . (int)$selectedKhata['patient_ids'][0]))) ?>" class="btn btn-sm btn-blood"><i class="bi bi-droplet-half me-1"></i>Issue Blood to Patient</a>
        <?php endif; ?>
        <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer me-1"></i>Print Khata Statement</button>
    </div>
</div>

<div class="bbms-card p-3 mb-3 border border-primary-subtle">
    <div class="row g-3 align-items-center">
        <div class="col-lg-6">
            <div class="text-uppercase small fw-bold text-primary mb-1"><?= $mode === 'hospital' ? 'Hospital / Party Account Khata (ہسپتال کھاتہ)' : 'Patient Khata (مریض کھاتہ)' ?></div>
            <h2 class="h4 fw-bold mb-1">
                <?= e($selectedKhata['name']) ?>
                <?php if ($isPatientScope && !empty($selectedKhata['blood_group'])): ?>
                    <span class="badge bg-danger ms-1 align-middle" style="font-size:0.75rem;"><?= e(format_blood_group($selectedKhata['blood_group'])) ?></span>
                <?php endif; ?>
            </h2>
            <div class="small text-muted">
                <?php if (!empty($selectedKhata['codes'])): ?>
                    <span class="me-2">Code(s): <code><?= e(implode(', ', $selectedKhata['codes'])) ?></code></span>
                <?php endif; ?>
                <?php if ($selectedKhata['phone'] !== ''): ?>
                    <span class="me-2"><i class="bi bi-telephone"></i> <?= e($selectedKhata['phone']) ?></span>
                <?php endif; ?>
                <?php if ($isPatientScope && $selectedKhata['hospital_name'] !== ''): ?>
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
                    <div class="p-2 rounded border khata-rec-bg">
                        <div class="khata-rec fw-semibold" style="font-size:0.72rem;">Due Balance (بقایا)</div>
                        <div class="fw-bold khata-rec"><?= format_money($selectedKhata['balance_amount']) ?></div>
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
            <select name="payment_method" class="form-select form-select-sm" data-no-search="1">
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

<?php if ($isPatientScope && has_any_perm(['finance.create', 'issues.issue', 'patients.create'])): ?>
<div class="bbms-card p-3 mb-3 border border-info-subtle bbms-no-print">
    <form method="post" class="row g-2 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_manual_patient_khata">
        <input type="hidden" name="mode" value="<?= e($mode) ?>">
        <input type="hidden" name="patient_name" value="<?= e($selectedKhata['name']) ?>">
        <input type="hidden" name="patient_phone" value="<?= e($selectedKhata['phone']) ?>">
        <input type="hidden" name="blood_group" value="<?= e($selectedKhata['blood_group'] ?? 'O+') ?>">
        <input type="hidden" name="hospital_id" value="<?= (int)$selectedKhata['hospital_id'] ?>">
        <input type="hidden" name="entry_type" value="receivable">
        <div class="col-md-3">
            <label class="form-label small fw-bold mb-1"><i class="bi bi-plus-circle me-1"></i>Add Manual Receivable (مریض کھاتہ اندراج)</label>
            <input type="number" step="0.01" min="0.01" name="amount" class="form-control form-control-sm" placeholder="Amount (PKR) *" required>
        </div>
        <div class="col-md-7">
            <label class="form-label small fw-semibold mb-1">Description / Reason</label>
            <input type="text" name="description" class="form-control form-control-sm" placeholder="e.g. Opening balance / Crossmatch / Additional charges">
        </div>
        <div class="col-md-2">
            <button type="submit" class="btn btn-sm btn-dark w-100 fw-semibold">Add to Khata</button>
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
                    <th class="text-center bbms-no-print">Return</th>
                    <th class="text-end">Bill / Debit (+)</th>
                    <th class="text-end text-success">Paid / Credit (-)</th>
                    <th class="text-end khata-rec">Running Balance (بقایا)</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $running = 0.0;
                foreach ($ledgerTimeline as $row):
                    $running = round($running + $row['debit'] - $row['credit'], 2);
                    $isPatPayRow = !empty($row['is_payment_row']);
                ?>
                <tr class="<?= $isPatPayRow ? 'table-success bg-opacity-10' : '' ?>">
                    <td class="text-nowrap">
                        <div><?= e(format_date($row['date'])) ?></div>
                        <div class="d-flex gap-2 align-items-center bbms-no-print" style="font-size:0.7rem;">
                            <a href="<?= e(url('pages/shift_sheet.php?date=' . urlencode($row['date']))) ?>" class="text-muted text-decoration-none"><i class="bi bi-calendar2-check"></i> Sheet</a>
                            <?php if (!empty($row['issue_id']) && (int)$row['issue_id'] > 0): ?>
                            <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$row['issue_id'])) ?>" class="khata-rec text-decoration-none fw-semibold"><i class="bi bi-receipt"></i> Bill</a>
                            <?php elseif (!empty($row['invoice_id']) && (int)$row['invoice_id'] > 0): ?>
                            <a href="<?= e(url('pages/issue_bill.php?invoice_id=' . (int)$row['invoice_id'])) ?>" class="khata-rec text-decoration-none fw-semibold"><i class="bi bi-receipt"></i> Bill</a>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td>
                        <code><?= e($row['ref']) ?></code>
                        <?php if (!empty($row['same_day_rcpt'])): ?>
                        <div class="text-muted" style="font-size:0.7rem;"><?= e($row['same_day_rcpt']) ?><?= !empty($row['same_day_method']) ? ' (' . e($row['same_day_method']) . ')' : '' ?></div>
                        <?php endif; ?>
                        <?php if (!$isPatPayRow && $row['voucher'] !== '' && $row['issue_id'] > 0): ?>
                            <div class="d-flex gap-2 align-items-center bbms-no-print" style="font-size:0.72rem;">
                                <a href="<?= e(url('pages/issue_bill.php?id=' . $row['issue_id'])) ?>" class="text-decoration-none"><i class="bi bi-receipt"></i> Bill</a>
                                <a href="<?= e(url('pages/issue_report.php?id=' . $row['issue_id'])) ?>" class="text-decoration-none text-danger"><?= e($row['voucher']) ?></a>
                            </div>
                        <?php elseif ($row['voucher'] !== ''): ?>
                            <div class="text-muted" style="font-size:0.7rem;">
                                Against: <?= e($row['voucher']) ?>
                                <?php if (!empty($row['issue_id']) && $row['issue_id'] > 0): ?>
                                &bull; <a href="<?= e(url('pages/issue_bill.php?id=' . (int)$row['issue_id'])) ?>" class="text-decoration-none bbms-no-print"><i class="bi bi-receipt"></i> Bill</a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td><?= e($row['particulars']) ?></td>
                    <td class="text-center bbms-no-print">
                        <?php if ($isPatPayRow && !empty($row['is_ledger_voucher']) && is_admin() && (int)($row['voucher_id'] ?? 0) > 0): ?>
                        <form method="post" class="d-inline" onsubmit="return confirm('Reverse receipt voucher <?= e($row['ref']) ?> (<?= e(format_money($row['credit'])) ?>)?\nKhata due balance will be restored.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="void_ledger_voucher">
                            <input type="hidden" name="voucher_id" value="<?= (int)$row['voucher_id'] ?>">
                            <input type="hidden" name="mode" value="<?= e($mode) ?>">
                            <input type="hidden" name="party_key" value="<?= e($selectedKey) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2 text-nowrap" title="Reverse receipt voucher"><i class="bi bi-arrow-counterclockwise me-1"></i>Reverse</button>
                        </form>
                        <?php elseif (!$isPatPayRow && $row['voucher'] !== '' && $row['issue_id'] > 0 && has_any_perm(['issues.issue', 'returns.create', 'inventory.create', 'finance.create'])): ?>
                        <?= bbms_render_return_issue_form(
                            (int)$row['issue_id'],
                            (string)$selectedKhata['name'],
                            '<input type="hidden" name="return_to" value="' . e('pages/party_ledger.php?mode=' . $mode . '&show=all&key=' . urlencode($selectedKey)) . '">',
                            'btn btn-sm btn-outline-danger py-0 px-2 text-nowrap',
                            'Return'
                        ) ?>
                        <?php else: ?>
                        <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end fw-semibold"><?= $row['debit'] > 0 ? format_money($row['debit']) : '—' ?></td>
                    <td class="text-end fw-semibold text-success"><?= $row['credit'] > 0 ? format_money($row['credit']) : '—' ?></td>
                    <td class="text-end fw-bold <?= $running > 0.009 ? 'khata-rec' : 'text-success' ?>"><?= format_money($running) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($ledgerTimeline)): ?><tr><td colspan="7" class="text-center text-muted py-4">No transactions recorded yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php elseif ($selectedSupplier !== null): ?>
<div class="d-flex justify-content-between align-items-center mb-3 bbms-no-print">
    <a href="<?= e(url('pages/party_ledger.php?mode=supplier')) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>All Suppliers Khata</a>
    <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer me-1"></i>Print Khata Statement</button>
</div>

<div class="bbms-card p-3 mb-3 border khata-pay-border">
    <div class="row align-items-center">
        <div class="col-md-6">
            <div class="text-uppercase small fw-bold khata-pay">Supplier Payable Khata (سپلائر کھاتہ — پیسے دینے ہیں)</div>
            <h2 class="h4 fw-bold mb-0"><?= e($selectedSupplier['name']) ?></h2>
        </div>
        <div class="col-md-6 text-md-end">
            <span class="me-3 small">Total Purchased: <strong><?= format_money($selectedSupplier['total_amount']) ?></strong></span>
            <span class="me-3 small text-success">Paid: <strong><?= format_money($selectedSupplier['paid_amount']) ?></strong></span>
            <span class="small khata-pay fw-bold">Payable Due: <?= format_money($selectedSupplier['due_amount']) ?></span>
        </div>
    </div>
</div>

<?php if ($selectedSupplier['due_amount'] > 0.009 && has_any_perm(['finance.approve', 'inventory.create'])): ?>
<div class="bbms-card p-3 mb-3 border khata-pay-border bg-light bbms-no-print">
    <div class="fw-bold khata-pay small mb-2"><i class="bi bi-cash-coin me-1"></i>Record Supplier Payment Voucher (رقم ادائیگی — پرانے بل فکس رہیں گے)</div>
    <form method="post" class="row g-2 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="record_supplier_payment_voucher">
        <input type="hidden" name="party_key" value="<?= e($selectedSupplier['key']) ?>">
        <div class="col-md-2">
            <label class="form-label small fw-semibold mb-1">Amount (PKR) *</label>
            <input type="number" step="0.01" min="0.01" max="<?= e(number_format($selectedSupplier['due_amount'], 2, '.', '')) ?>" name="pay_amount" class="form-control form-control-sm fw-bold" value="<?= e(number_format($selectedSupplier['due_amount'], 2, '.', '')) ?>" required>
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold mb-1">Method</label>
            <select name="payment_method" class="form-select form-select-sm" data-no-search="1">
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
            <input type="text" name="pay_note" class="form-control form-control-sm" placeholder="Optional note">
        </div>
        <div class="col-md-2">
            <button type="submit" class="btn btn-sm btn-khata-pay w-100 fw-semibold"><i class="bi bi-check2-circle me-1"></i>Pay Voucher</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="bbms-card">
    <div class="bbms-card-header"><span><i class="bi bi-list-check me-2"></i>Running Payable Statement (بل اور ادائیگی کا مکمل کھاتہ)</span></div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light">
                <tr>
                    <th>Date</th>
                    <th>Code / Voucher</th>
                    <th>Description (تفصیل)</th>
                    <th>Method</th>
                    <th class="text-end">Bill / Debit (+)</th>
                    <th class="text-end text-success">Paid (-)</th>
                    <th class="text-end khata-pay">Running Balance (دینے ہیں)</th>
                    <th class="text-center bbms-no-print">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $spRunning = 0.0;
                foreach ($payableTimeline as $ptRow):
                    $spRunning = round($spRunning + $ptRow['debit'] - $ptRow['credit'], 2);
                    $isVch = !empty($ptRow['is_voucher']);
                    $ex = $ptRow['expense'];
                ?>
                <tr class="<?= $isVch ? 'table-success bg-opacity-10' : '' ?>">
                    <td class="text-nowrap">
                        <div class="fw-semibold"><?= e(format_date($ptRow['date'])) ?></div>
                        <?php if (!$isVch && $ex): ?>
                        <div class="d-flex gap-2 align-items-center bbms-no-print" style="font-size:0.7rem;">
                            <a href="<?= e(url('pages/shift_sheet.php?date=' . urlencode($ex['expense_date']))) ?>" class="text-muted text-decoration-none"><i class="bi bi-calendar2-check"></i> Sheet</a>
                            <a href="<?= e(url('pages/purchase_bill.php?id=' . (int)$ex['id'])) ?>" class="khata-pay text-decoration-none fw-semibold"><i class="bi bi-receipt"></i> Bill</a>
                        </div>
                        <?php endif; ?>
                    </td>
                    <td><code><?= e($ptRow['code']) ?></code></td>
                    <td>
                        <?php if ($isVch): ?>
                            <span class="badge bg-success-subtle text-success me-1">Payment Voucher</span>
                        <?php elseif ($ptRow['is_due']): ?>
                            <span class="badge khata-pay-bg border me-1">Due Bill</span>
                        <?php else: ?>
                            <span class="badge bg-secondary-subtle text-dark me-1">Paid Bill</span>
                        <?php endif; ?>
                        <span><?= e($ptRow['description']) ?></span>
                    </td>
                    <td><span class="badge <?= (!$isVch && $ptRow['is_due']) ? 'khata-pay-bg border' : 'bg-success-subtle text-success' ?>"><?= e($ptRow['method']) ?></span></td>
                    <td class="text-end fw-semibold"><?= $ptRow['debit'] > 0 ? format_money($ptRow['debit']) : '—' ?></td>
                    <td class="text-end fw-bold text-success"><?= $ptRow['credit'] > 0 ? format_money($ptRow['credit']) : '—' ?></td>
                    <td class="text-end fw-bold <?= $spRunning > 0.009 ? 'khata-pay' : 'text-success' ?>"><?= format_money($spRunning) ?></td>
                    <td class="bbms-no-print text-center">
                        <?php if ($isVch && is_admin() && (int)$ptRow['voucher_id'] > 0): ?>
                        <form method="post" class="d-inline" onsubmit="return confirm('Reverse payment voucher <?= e($ptRow['code']) ?> (<?= e(format_money($ptRow['credit'])) ?>)?\nSupplier due balance will be restored.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="void_ledger_voucher">
                            <input type="hidden" name="voucher_id" value="<?= (int)$ptRow['voucher_id'] ?>">
                            <input type="hidden" name="mode" value="supplier">
                            <input type="hidden" name="party_key" value="<?= e($selectedSupplier['key']) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2 text-nowrap"><i class="bi bi-arrow-counterclockwise me-1"></i>Reverse</button>
                        </form>
                        <?php elseif (!$isVch && $ex && has_any_perm(['finance.approve', 'inventory.create'])): ?>
                        <button type="button"
                                class="btn btn-sm btn-outline-dark py-0 px-2 text-nowrap pl-btn-edit-exp"
                                data-id="<?= (int)$ex['id'] ?>"
                                data-code="<?= e($ex['expense_code']) ?>"
                                data-vendor="<?= e($ex['vendor_name']) ?>"
                                data-amount="<?= e(number_format((float)$ex['amount'], 2, '.', '')) ?>"
                                data-method="<?= e($ex['payment_method']) ?>"
                                data-is-due="<?= ($ptRow['is_due'] && $selectedSupplier['due_amount'] > 0.009) ? '1' : '0' ?>"
                                data-party-key="<?= e($selectedSupplier['key']) ?>"
                                title="Pay Voucher or Edit Entry">
                            <i class="bi bi-pencil-square me-1"></i><?= ($ptRow['is_due'] && $selectedSupplier['due_amount'] > 0.009) ? 'Pay / Edit' : 'Edit' ?>
                        </button>
                        <?php else: ?>
                        <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($payableTimeline)): ?><tr><td colspan="8" class="text-center text-muted py-4">No payable entries recorded yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php else: ?>
<?php if (!$isPatientScope): ?>
<ul class="nav nav-tabs mb-3 bbms-no-print">
    <li class="nav-item">
        <a class="nav-link <?= in_array($mode, ['party', 'all'], true) ? 'active fw-bold text-dark' : '' ?>" href="<?= e(url('pages/party_ledger.php?mode=party')) ?>">
            <i class="bi bi-building me-1"></i>All Parties — Hospitals &amp; Suppliers (<?= count($unifiedParties) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $mode === 'hospital' ? 'active fw-bold khata-rec' : 'khata-rec' ?>" href="<?= e(url('pages/party_ledger.php?mode=hospital')) ?>">
            <i class="bi bi-hospital me-1"></i>Hospital / Regular Parties (<?= count($hospitalKhatas) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $mode === 'supplier' ? 'active fw-bold khata-pay' : 'khata-pay' ?>" href="<?= e(url('pages/party_ledger.php?mode=supplier')) ?>">
            <i class="bi bi-box-seam me-1"></i>Supplier Payable (<?= count($supplierKhatas) ?>)
        </a>
    </li>
</ul>
<?php endif; ?>

<?php if (in_array($mode, ['party', 'all'], true)):
    $filteredUnified = array_values(array_filter($unifiedParties, function ($up) use ($dueOnly, $searchQ) {
        if ($dueOnly && $up['receivable_due'] <= 0.009 && $up['payable_due'] <= 0.009) return false;
        if ($searchQ !== '') {
            $hay = $up['name'] . ' ' . $up['phone'] . ' ' . implode(' ', $up['codes']);
            if (stripos($hay, $searchQ) === false) return false;
        }
        return true;
    }));
?>
<!-- COMBINED PARTY SEARCH + ADD PARTY SIDE BY SIDE -->
<div class="row g-3 mb-3 bbms-no-print">
    <div class="col-lg-6">
        <div class="bbms-card p-3 h-100">
            <div class="row g-2 align-items-end">
                <div class="col-12">
                    <label class="form-label fw-bold mb-1 text-dark" style="font-size:0.95rem;"><i class="bi bi-search me-1"></i>Open Any Party Combined Khata (لینے و دینے والا حساب دیکھیں)</label>
                    <select id="plUnifiedJump" class="form-select fw-bold" style="font-size:1.05rem;" data-searchable="1">
                        <option value="">-- Search &amp; Select Party Name --</option>
                        <?php foreach ($unifiedParties as $up):
                            $tag = [];
                            if ($up['receivable_due'] > 0) $tag[] = 'Rec: ' . number_format($up['receivable_due'], 0);
                            if ($up['payable_due'] > 0) $tag[] = 'Pay: ' . number_format($up['payable_due'], 0);
                        ?>
                        <option value="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&party=' . urlencode($up['name']))) ?>">
                            <?= e($up['name']) ?><?= $up['phone'] ? ' (' . e($up['phone']) . ')' : '' ?><?= !empty($tag) ? ' [' . implode(' | ', $tag) . ']' : '' ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-8">
                    <label class="form-label small fw-semibold mb-1">Filter Party List (Live Search)</label>
                    <input type="text" id="plLiveFilter" class="form-control form-control-sm" value="<?= e($searchQ) ?>" placeholder="Type party name or phone to filter list...">
                </div>
                <div class="col-sm-4 d-grid">
                    <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&show=' . ($dueOnly ? 'all' : 'due'))) ?>" class="btn btn-sm <?= $dueOnly ? 'btn-outline-dark' : 'btn-outline-primary' ?> fw-semibold">
                        <?= $dueOnly ? 'Show All Parties' : 'Only Open Due' ?>
                    </a>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="bbms-card p-3 h-100 border border-primary-subtle">
            <form method="post" class="row g-2 align-items-end">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_manual_khata">
                <input type="hidden" name="return_mode" value="<?= e($mode) ?>">
                <div class="col-sm-7">
                    <label class="form-label small fw-bold text-primary mb-1"><i class="bi bi-plus-circle me-1"></i>Add Party / Khata *</label>
                    <input type="text" name="party_name" class="form-control form-control-sm fw-semibold" placeholder="Hospital / Clinic / Supplier Name *" required>
                </div>
                <div class="col-sm-5">
                    <label class="form-label small fw-semibold mb-1">Phone</label>
                    <input type="text" name="party_phone" class="form-control form-control-sm" placeholder="0300-...">
                </div>
                <div class="col-sm-5">
                    <label class="form-label small fw-semibold mb-1">Khata Type (اختیاری)</label>
                    <select name="entry_type" id="plManualType" class="form-select form-select-sm" data-no-search="1">
                        <option value="none">Register Party Only (0 Balance)</option>
                        <option value="receivable">Receivable — لینے ہیں (+)</option>
                        <option value="payable">Payable — دینے ہیں (-)</option>
                    </select>
                </div>
                <div class="col-sm-3" id="plManualAmtWrap">
                    <label class="form-label small fw-semibold mb-1">Amount (PKR)</label>
                    <input type="number" step="0.01" min="0" name="amount" id="plManualAmt" class="form-control form-control-sm" value="0">
                </div>
                <div class="col-sm-4 d-grid ms-auto">
                    <button type="submit" class="btn btn-sm btn-primary fw-semibold">Save Party / Khata</button>
                </div>
                <div class="col-12" id="plManualDescWrap">
                    <input type="text" name="description" class="form-control form-control-sm" placeholder="Optional note / opening balance reason...">
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ALL PARTIES LINE-BY-LINE DIRECTORY -->
<div class="bbms-card">
    <div class="bbms-card-header fw-bold">
        <span><i class="bi bi-list-ol text-primary me-2"></i>All Registered &amp; Active Parties (تمام پارٹیز کی فہرست)</span>
        <span class="badge bg-dark" id="plPartyCount" data-unit="Parties"><?= count($filteredUnified) ?> Parties</span>
    </div>
    <div class="table-responsive" style="max-height:70vh; overflow:auto;">
        <table class="table table-hover align-middle mb-0" style="font-size:0.9rem;" id="plUnifiedTable" data-sortable="1">
            <thead class="table-light" style="position:sticky; top:0; z-index:2;">
                <tr>
                    <th style="width:45px;">#</th>
                    <th>Party Name</th>
                    <th>Type</th>
                    <th>Phone</th>
                    <th class="text-end khata-rec">Receivable (لینے ہیں)</th>
                    <th class="text-end khata-pay">Payable (دینے ہیں)</th>
                    <th class="text-end">Net</th>
                    <th data-no-sort="1">Combined Khata</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($filteredUnified as $idx => $up): ?>
                <tr class="pl-party-row" data-search="<?= e(strtolower($up['name'] . ' ' . $up['phone'] . ' ' . implode(' ', $up['codes']))) ?>">
                    <td class="text-muted"><?= $idx + 1 ?></td>
                    <td>
                        <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&party=' . urlencode($up['name']))) ?>" class="fw-bold text-decoration-none text-dark fs-6"><?= e($up['name']) ?></a>
                    </td>
                    <td>
                        <?php foreach ($up['categories'] as $cat): ?>
                            <span class="badge bg-light text-dark border"><?= e($cat) ?></span>
                        <?php endforeach; ?>
                    </td>
                    <td class="text-muted"><?= e($up['phone'] ?: '—') ?></td>
                    <td class="text-end fw-bold <?= $up['receivable_due'] > 0 ? 'khata-rec' : 'text-muted' ?>"><?= $up['receivable_due'] > 0 ? format_money($up['receivable_due']) : '—' ?></td>
                    <td class="text-end fw-bold <?= $up['payable_due'] > 0 ? 'khata-pay' : 'text-muted' ?>"><?= $up['payable_due'] > 0 ? format_money($up['payable_due']) : '—' ?></td>
                    <td class="text-end fw-bold <?= $up['net_balance'] > 0 ? 'khata-rec' : ($up['net_balance'] < 0 ? 'khata-pay' : 'text-muted') ?>">
                        <?= abs($up['net_balance']) > 0.009 ? format_money(abs($up['net_balance'])) . ($up['net_balance'] > 0 ? ' (Rec)' : ' (Pay)') : 'Clear' ?>
                    </td>
                    <td>
                        <div class="d-flex gap-1 align-items-center">
                            <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&party=' . urlencode($up['name']))) ?>" class="btn btn-sm btn-outline-primary py-0 px-2 text-nowrap">Open Khata</a>
                            <?php if ($up['receivable_due'] <= 0.009 && $up['payable_due'] <= 0.009 && has_any_perm(['issues.issue', 'hospitals.create', 'finance.create', 'finance.approve'])): ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('Delete zero-balance Party Khata for <?= e(addslashes($up['name'])) ?>? Historical bills & shift cash remain safe.');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete_party_khata">
                                <input type="hidden" name="party_name" value="<?= e($up['name']) ?>">
                                <input type="hidden" name="hospital_id" value="<?= (int)$up['hospital_id'] ?>">
                                <input type="hidden" name="return_mode" value="<?= e($mode) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" title="Delete Zero-Balance Party Khata"><i class="bi bi-trash"></i></button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($filteredUnified)): ?><tr><td colspan="8" class="text-center text-muted py-4">No parties found yet. Add a party above.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php elseif ($mode === 'supplier'):
    $filteredSuppliers = array_values(array_filter($supplierKhatas, function ($sk) use ($dueOnly, $searchQ) {
        if ($dueOnly && $sk['due_amount'] <= 0.009) return false;
        if ($searchQ !== '' && stripos($sk['name'], $searchQ) === false) return false;
        return true;
    }));
?>
<div class="bbms-card p-3 mb-3 bbms-no-print">
    <form method="get" class="row g-2 align-items-center">
        <input type="hidden" name="mode" value="supplier">
        <div class="col-md-5"><input type="text" name="q" class="form-control form-control-sm" value="<?= e($searchQ) ?>" placeholder="Search Supplier Name..."></div>
        <div class="col-md-3">
            <select name="show" class="form-select form-select-sm" onchange="this.form.submit()" data-no-search="1">
                <option value="due" <?= $dueOnly ? 'selected' : '' ?>>With Due Balance Only</option>
                <option value="all" <?= !$dueOnly ? 'selected' : '' ?>>All Suppliers</option>
            </select>
        </div>
        <div class="col-md-4 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-primary fw-semibold">Search</button>
            <a href="<?= e(url('pages/party_ledger.php?mode=supplier&show=' . ($dueOnly ? 'all' : 'due'))) ?>" class="btn btn-sm <?= $dueOnly ? 'btn-khata-pay fw-semibold' : 'btn-outline-khata-pay fw-semibold' ?> text-nowrap"><?= $dueOnly ? 'Show All Suppliers' : 'Only Open Due' ?></a>
            <a href="<?= e(url('pages/party_ledger.php?mode=supplier')) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
        </div>
    </form>
</div>
<div class="bbms-card">
    <div class="bbms-card-header khata-pay-bg fw-bold">
        <span><i class="bi bi-box-seam me-2"></i>Supplier Payable Khata (سپلائرز جن کو پیسے دینے ہیں)</span>
        <span class="badge khata-pay-badge"><?= count($filteredSuppliers) ?> Suppliers</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" style="font-size:0.9rem;">
            <thead class="table-light"><tr><th>Supplier Name</th><th>Last Date</th><th class="text-center">Bills (Due)</th><th class="text-end">Total Purchased</th><th class="text-end text-success">Paid</th><th class="text-end khata-pay">Payable Due</th><th class="text-end">Action</th></tr></thead>
            <tbody>
                <?php foreach ($filteredSuppliers as $sk): ?>
                <tr>
                    <td><a href="<?= e(url('pages/party_ledger.php?mode=supplier&key=' . urlencode($sk['key']))) ?>" class="fw-bold text-decoration-none text-dark"><?= e($sk['name']) ?></a></td>
                    <td class="text-nowrap"><?= e(format_date($sk['last_date'])) ?></td>
                    <td class="text-center"><?= (int)$sk['bill_count'] ?> <?= $sk['due_count'] > 0 ? '<span class="badge khata-pay-badge">' . (int)$sk['due_count'] . ' due</span>' : '' ?></td>
                    <td class="text-end fw-semibold"><?= format_money($sk['total_amount']) ?></td>
                    <td class="text-end text-success fw-semibold"><?= format_money($sk['paid_amount']) ?></td>
                    <td class="text-end fw-bold <?= $sk['due_amount'] > 0 ? 'khata-pay' : 'text-muted' ?>"><?= format_money($sk['due_amount']) ?></td>
                    <td class="text-end text-nowrap">
                        <a href="<?= e(url('pages/party_ledger.php?mode=supplier&key=' . urlencode($sk['key']))) ?>" class="btn btn-sm <?= $sk['due_amount'] > 0 ? 'btn-khata-pay' : 'btn-outline-khata-pay' ?> py-1 px-2 fw-semibold"><?= $sk['due_amount'] > 0 ? 'Khata / Pay' : 'Open Khata' ?></a>
                        <?php if (has_perm('inventory.create')): ?>
                        <a href="<?= e(url('pages/stock_purchase.php')) ?>" class="btn btn-sm btn-outline-secondary py-1 px-2" title="Stock In / Purchase Blood from Supplier"><i class="bi bi-bag-plus"></i></a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($filteredSuppliers)): ?><tr><td colspan="7" class="text-center text-muted py-4">No supplier accounts match the filter.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php else:
    $list = ($mode === 'hospital') ? $hospitalKhatas : $activePatientOrBuyerList;
    $filtered = array_values(array_filter($list, function ($k) use ($dueOnly, $searchQ) {
        if ($dueOnly && $k['balance_amount'] <= 0.009) return false;
        if ($searchQ !== '') {
            $hay = $k['name'] . ' ' . $k['phone'] . ' ' . $k['hospital_name'] . ' ' . implode(' ', $k['codes']);
            if (stripos($hay, $searchQ) === false) return false;
        }
        return true;
    }));
?>
<?php if ($isPatientScope): ?>
<div class="row g-3 align-items-start">
    <!-- LEFT MAIN AREA: Receivable Card + All Patients Khata List -->
    <div class="col-xl-9 col-lg-8">
        <div class="bbms-stat-card py-2 px-3 mb-3 border-start border-4 khata-rec-border khata-rec-bg bbms-no-print">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <div class="small fw-bold khata-rec"><i class="bi bi-person-vcard-fill me-1"></i>PATIENT RECEIVABLE KHATA (مریض کھاتہ — لینے ہیں)</div>
                    <div class="fs-3 fw-bold khata-rec lh-sm"><?= format_money($totalPatientReceivable) ?></div>
                </div>
                <span class="badge khata-rec-badge badge-due-bills"><?= $duePatientCount ?> Open / <?= count($patientKhatas) ?> Patients</span>
            </div>
        </div>

        <div class="bbms-card">
            <div class="bbms-card-header khata-rec-bg fw-bold">
                <span><i class="bi bi-person-vcard me-2"></i>All Patients Khata (مریض کھاتہ — لینے ہیں)</span>
                <span class="badge khata-rec-badge badge-due-bills" id="plPartyCount" data-unit="Patients"><?= count($filtered) ?> Patients</span>
            </div>
            <div class="table-responsive" style="max-height:70vh; overflow:auto;">
                <table class="table table-sm table-hover align-middle mb-0" style="font-size:0.82rem;" id="plUnifiedTable" data-sortable="1">
                    <thead class="table-light" style="position:sticky; top:0; z-index:2;">
                        <tr>
                            <th style="width:32px;">#</th>
                            <th>Patient Name &amp; Hospital</th>
                            <th>Code / Last Bill</th>
                            <th class="text-center">Bills</th>
                            <th class="text-end">Total</th>
                            <th class="text-end text-success">Paid</th>
                            <th class="text-end khata-rec">Due</th>
                            <th data-no-sort="1">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($filtered as $idx => $k): ?>
                        <tr class="pl-party-row" data-search="<?= e(strtolower($k['name'] . ' ' . $k['phone'] . ' ' . $k['hospital_name'] . ' ' . ($k['blood_group'] ?? '') . ' ' . implode(' ', $k['codes']))) ?>">
                            <td class="text-muted"><?= $idx + 1 ?></td>
                            <td>
                                <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&key=' . urlencode($k['key']))) ?>" class="fw-bold text-decoration-none text-dark"><?= e($k['name']) ?></a>
                                <?php if (!empty($k['blood_group'])): ?>
                                    <span class="badge bg-danger-subtle text-danger ms-1"><?= e(format_blood_group($k['blood_group'])) ?></span>
                                <?php endif; ?>
                                <?php if ($k['hospital_name'] !== ''): ?><div class="text-muted" style="font-size:0.74rem;"><?= e($k['hospital_name']) ?></div><?php endif; ?>
                            </td>
                            <td style="font-size:0.75rem;">
                                <?php if (!empty($k['codes'])): ?><code><?= e(implode(', ', array_slice($k['codes'], 0, 2))) ?></code><?php endif; ?>
                                <?php if ($k['last_date'] !== ''): ?><div class="text-muted"><?= e(format_date($k['last_date'])) ?></div><?php endif; ?>
                                <?php if ($k['phone'] !== ''): ?><div class="text-muted"><?= e($k['phone']) ?></div><?php endif; ?>
                            </td>
                            <td class="text-center text-nowrap">
                                <span class="fw-semibold"><?= (int)$k['bill_count'] ?></span>
                                <?= $k['due_bill_count'] > 0 ? '<span class="badge khata-rec-badge badge-due-bills ms-1">' . (int)$k['due_bill_count'] . ' due</span>' : '' ?>
                            </td>
                            <td class="text-end text-nowrap"><?= format_money($k['total_amount']) ?></td>
                            <td class="text-end text-success text-nowrap"><?= format_money($k['paid_amount']) ?></td>
                            <td class="text-end fw-bold text-nowrap <?= $k['balance_amount'] > 0 ? 'khata-rec' : 'text-muted' ?>"><?= format_money($k['balance_amount']) ?></td>
                            <td class="text-nowrap">
                                <div class="d-flex gap-1">
                                    <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&key=' . urlencode($k['key']))) ?>" class="btn btn-sm <?= $k['balance_amount'] > 0 ? 'btn-khata-rec' : 'btn-outline-dark' ?> py-0 px-2 text-nowrap fw-semibold">
                                        <?= $k['balance_amount'] > 0 ? 'Collect' : 'Open' ?>
                                    </a>
                                    <?php if (!empty($k['patient_ids'])): ?>
                                    <a href="<?= e(url('pages/quick_issue.php?mode=existing&party=' . urlencode('P:' . (int)$k['patient_ids'][0]))) ?>" class="btn btn-sm btn-outline-danger py-0 px-1 text-nowrap" title="Issue Blood"><i class="bi bi-droplet-half"></i></a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($filtered)): ?><tr><td colspan="8" class="text-center text-muted py-4">No patient accounts found.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- RIGHT SIDEBAR RAIL: Quick Buttons, Search, Filter & Add Patient -->
    <div class="col-xl-3 col-lg-4 bbms-no-print">
        <div class="bbms-card p-3 mb-3">
            <div class="small fw-bold text-uppercase text-muted mb-2"><i class="bi bi-lightning-charge me-1"></i>Quick Actions</div>
            <div class="d-grid gap-2">
                <a href="<?= e(url('pages/quick_issue.php')) ?>" class="btn btn-sm btn-blood fw-semibold"><i class="bi bi-droplet-half me-1"></i>Issue Blood to Patient</a>
                <div class="d-flex gap-2">
                    <a href="<?= e(url('pages/simple_reports.php?tab=due')) ?>" class="btn btn-sm btn-outline-khata-rec flex-fill fw-semibold"><i class="bi bi-exclamation-circle me-1"></i>Due List</a>
                    <a href="<?= e(url('pages/party_ledger.php?mode=hospital')) ?>" class="btn btn-sm btn-outline-dark flex-fill fw-semibold"><i class="bi bi-building me-1"></i>Party Khata</a>
                </div>
            </div>
        </div>

        <div class="bbms-card p-3 mb-3">
            <div class="small fw-bold mb-2"><i class="bi bi-search me-1"></i>Search &amp; Filter Patient Khata</div>
            <div class="mb-2">
                <label class="form-label small text-muted mb-1">Open Patient Directly (تلاش کریں)</label>
                <select id="plUnifiedJump" class="form-select form-select-sm" data-searchable="1">
                    <option value="">-- Search Name / Phone / Code --</option>
                    <?php foreach ($list as $k): ?>
                    <option value="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&key=' . urlencode($k['key']))) ?>">
                        <?= e($k['name']) ?><?= !empty($k['blood_group']) ? ' (' . e(format_blood_group($k['blood_group'])) . ')' : '' ?><?= $k['phone'] !== '' ? ' — ' . e($k['phone']) : '' ?><?= $k['balance_amount'] > 0 ? ' [Due: ' . number_format($k['balance_amount'], 0) . ']' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-2">
                <label class="form-label small text-muted mb-1">Live Filter Table</label>
                <input type="text" id="plLiveFilter" class="form-control form-control-sm" value="<?= e($searchQ) ?>" placeholder="Type name, phone, code, or hospital...">
            </div>
            <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&show=' . ($dueOnly ? 'all' : 'due'))) ?>" class="btn btn-sm <?= $dueOnly ? 'btn-dark' : 'btn-outline-khata-rec' ?> w-100 fw-semibold">
                <?= $dueOnly ? 'Show All Patients' : 'Show Only Open Due Patients' ?>
            </a>
        </div>

        <?php if (has_any_perm(['issues.issue', 'patients.create', 'finance.create'])): ?>
        <div class="bbms-card p-3 border khata-rec-border">
            <div class="small fw-bold khata-rec mb-2"><i class="bi bi-person-plus-fill me-1"></i>Add Patient to Khata</div>
            <form method="post" class="row g-2">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_manual_patient_khata">
                <input type="hidden" name="mode" value="<?= e($mode) ?>">
                <div class="col-12">
                    <input type="text" name="patient_name" class="form-control form-control-sm" placeholder="Patient Full Name *" required>
                </div>
                <div class="col-7">
                    <input type="text" name="patient_phone" class="form-control form-control-sm" placeholder="Phone (0300-...)">
                </div>
                <div class="col-5">
                    <select name="blood_group" class="form-select form-select-sm" data-no-search="1">
                        <?php foreach ($bloodGroups as $bg): ?>
                        <option value="<?= e($bg) ?>" <?= $bg === 'O+' ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12">
                    <select name="hospital_id" class="form-select form-select-sm" data-searchable="1">
                        <?php foreach ($activeHospitals as $ah): ?>
                        <option value="<?= (int)$ah['id'] ?>"><?= e($ah['hospital_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6">
                    <select name="entry_type" id="plManualType" class="form-select form-select-sm" data-no-search="1">
                        <option value="none">0 Balance Only</option>
                        <option value="receivable">Receivable (+)</option>
                    </select>
                </div>
                <div class="col-6" id="plManualAmtWrap">
                    <input type="number" step="0.01" min="0" name="amount" id="plManualAmt" class="form-control form-control-sm" value="0" placeholder="PKR">
                </div>
                <div class="col-12" id="plManualDescWrap">
                    <input type="text" name="description" class="form-control form-control-sm" placeholder="Optional note / opening balance reason...">
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-sm btn-khata-rec w-100 fw-semibold">Save Patient Khata</button>
                </div>
            </form>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php else: ?>
<div class="bbms-card p-3 mb-3 bbms-no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-5">
            <label class="form-label small fw-bold mb-1"><i class="bi bi-search me-1"></i>Open Hospital Khata</label>
            <select id="plUnifiedJump" class="form-select form-select-sm" data-searchable="1">
                <option value="">-- Search &amp; Select Hospital --</option>
                <?php foreach ($list as $k): ?>
                <option value="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&key=' . urlencode($k['key']))) ?>">
                    <?= e($k['name']) ?><?= $k['phone'] !== '' ? ' — ' . e($k['phone']) : '' ?><?= $k['balance_amount'] > 0 ? ' [Due: ' . number_format($k['balance_amount'], 0) . ']' : '' ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label small fw-semibold mb-1">Filter List (Live Search)</label>
            <input type="text" id="plLiveFilter" class="form-control form-control-sm" value="<?= e($searchQ) ?>" placeholder="Type hospital name, phone, or code...">
        </div>
        <div class="col-md-3">
            <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&show=' . ($dueOnly ? 'all' : 'due'))) ?>" class="btn btn-sm <?= $dueOnly ? 'btn-danger fw-semibold' : 'btn-outline-danger fw-semibold' ?> w-100">
                <?= $dueOnly ? 'Show All Hospitals' : 'Only Open Due' ?>
            </a>
        </div>
    </div>
</div>

<div class="bbms-card">
    <div class="bbms-card-header khata-rec-bg fw-bold">
        <span><i class="bi bi-hospital me-2"></i>Hospital / Regular Party Khatas</span>
        <span class="badge khata-rec-badge badge-due-bills" id="plPartyCount" data-unit="Accounts"><?= count($filtered) ?> Accounts</span>
    </div>
    <div class="table-responsive" style="max-height:70vh; overflow:auto;">
        <table class="table table-sm table-hover align-middle mb-0" style="font-size:0.84rem;" id="plUnifiedTable" data-sortable="1">
            <thead class="table-light" style="position:sticky; top:0; z-index:2;">
                <tr>
                    <th style="width:45px;">#</th>
                    <th>Hospital / Account Name</th>
                    <th>Code / Phone</th>
                    <th>Last Bill</th>
                    <th class="text-center">Bills (Due)</th>
                    <th class="text-end">Total</th>
                    <th class="text-end text-success">Paid</th>
                    <th class="text-end khata-rec">Due Balance</th>
                    <th data-no-sort="1">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($filtered as $idx => $k): ?>
                <tr class="pl-party-row" data-search="<?= e(strtolower($k['name'] . ' ' . $k['phone'] . ' ' . $k['hospital_name'] . ' ' . implode(' ', $k['codes']))) ?>">
                    <td class="text-muted"><?= $idx + 1 ?></td>
                    <td>
                        <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&key=' . urlencode($k['key']))) ?>" class="fw-bold text-decoration-none text-dark"><?= e($k['name']) ?></a>
                    </td>
                    <td>
                        <?php if (!empty($k['codes'])): ?><code><?= e(implode(', ', array_slice($k['codes'], 0, 2))) ?></code><?php endif; ?>
                        <?php if ($k['phone'] !== ''): ?><div class="text-muted small"><?= e($k['phone']) ?></div><?php endif; ?>
                    </td>
                    <td><?= $k['last_date'] !== '' ? e(format_date($k['last_date'])) : '<span class="text-muted">—</span>' ?></td>
                    <td class="text-center"><?= (int)$k['bill_count'] ?> <?= $k['due_bill_count'] > 0 ? '<span class="badge khata-rec-badge badge-due-bills ms-1">' . (int)$k['due_bill_count'] . ' due</span>' : '' ?></td>
                    <td class="text-end"><?= format_money($k['total_amount']) ?></td>
                    <td class="text-end text-success"><?= format_money($k['paid_amount']) ?></td>
                    <td class="text-end fw-bold <?= $k['balance_amount'] > 0 ? 'khata-rec' : 'text-muted' ?>"><?= format_money($k['balance_amount']) ?></td>
                    <td>
                        <div class="d-flex gap-1">
                            <a href="<?= e(url('pages/party_ledger.php?mode=' . urlencode($mode) . '&key=' . urlencode($k['key']))) ?>" class="btn btn-sm <?= $k['balance_amount'] > 0 ? 'btn-khata-rec' : 'btn-outline-dark' ?> py-1 px-2 text-nowrap">
                                <?= $k['balance_amount'] > 0 ? 'Khata / Collect' : 'Open Khata' ?>
                            </a>
                            <a href="<?= e(url('pages/bulk_sale.php?mode=existing&party=' . urlencode('H:' . (int)$k['hospital_id']))) ?>" class="btn btn-sm btn-outline-danger py-1 px-2 text-nowrap" title="Stock Out / Supply Blood to Party"><i class="bi bi-truck"></i></a>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($filtered)): ?><tr><td colspan="9" class="text-center text-muted py-4">No hospital accounts found.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>

<!-- Manage Payable / Partial Pay / Switch Cash <-> Due Modal -->
<div class="modal fade bbms-no-print" id="plEditExpModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2 bg-light">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-pencil-square me-1"></i>Manage Payable Entry (<span id="plExpEditCode"></span>)</h6>
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <!-- Quick Pay Section (shown only when entry is Due) -->
                <form method="post" id="plExpPayForm" class="border border-primary-subtle bg-primary-subtle bg-opacity-10 rounded p-2 mb-3 d-none">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="settle_supplier_expense">
                    <input type="hidden" name="expense_id" id="plExpPayId" value="">
                    <input type="hidden" name="party_key" id="plExpPayPartyKey" value="">
                    <input type="hidden" name="return_party" id="plExpPayRetParty" value="">
                    <input type="hidden" name="return_mode" id="plExpPayRetMode" value="party">
                    <div class="small fw-bold khata-pay mb-2"><i class="bi bi-cash-coin me-1"></i>Pay Full or Partial Amount</div>
                    <div class="row g-2 align-items-end">
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-1">Pay Amount (PKR)</label>
                            <input type="number" step="0.01" min="0.01" name="pay_amount" id="plExpPayAmt" class="form-control form-control-sm fw-bold" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-1">Method</label>
                            <select name="payment_method" class="form-select form-select-sm" data-no-search="1">
                                <?php foreach ($cashMethods as $cm): ?>
                                <option value="<?= e($cm['item_label']) ?>"><?= e($cm['item_label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Note / Remarks (Optional)</label>
                            <input type="text" name="pay_note" id="plExpPayNote" class="form-control form-control-sm" placeholder="e.g. Partial paid via cash, rest pending">
                        </div>
                        <div class="col-12 d-grid">
                            <button type="submit" class="btn btn-sm btn-khata-pay fw-semibold"><i class="bi bi-check2-circle me-1"></i>Confirm Pay</button>
                        </div>
                    </div>
                </form>

                <!-- Edit / Switch Cash <-> Due Section -->
                <form method="post" id="plExpEditForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="update_supplier_expense">
                    <input type="hidden" name="expense_id" id="plExpEditId" value="">
                    <input type="hidden" name="party_key" id="plExpEditPartyKey" value="">
                    <input type="hidden" name="return_party" id="plExpEditRetParty" value="">
                    <input type="hidden" name="return_mode" id="plExpEditRetMode" value="party">
                    <div class="small fw-bold text-dark mb-2"><i class="bi bi-sliders me-1"></i>Edit Details / Switch Cash &harr; Due</div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold mb-1">Supplier / Party Name</label>
                        <input type="text" name="new_vendor" id="plExpEditVendor" class="form-control form-control-sm" required>
                    </div>
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-1">Payment Method</label>
                            <select name="new_method" id="plExpEditMethod" class="form-select form-select-sm" data-no-search="1">
                                <option value="Payment Due">Payment Due (دینے ہیں / Khata)</option>
                                <?php foreach ($cashMethods as $cm): ?>
                                <option value="<?= e($cm['item_label']) ?>"><?= e($cm['item_label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-1">Amount (PKR)</label>
                            <input type="number" step="0.01" min="1" name="new_amount" id="plExpEditAmt" class="form-control form-control-sm fw-bold" required>
                        </div>
                    </div>
                    <div class="form-text mt-2">
                        Switch <strong>Cash &harr; Payment Due</strong> to reverse Cash Expense or adjust supplier details cleanly.
                    </div>
                    <div class="d-flex justify-content-end gap-2 mt-3 pt-2 border-top">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-sm btn-dark fw-semibold"><i class="bi bi-save me-1"></i>Save Correction</button>
                    </div>
                </form>
                <form method="post" id="plExpDelForm" class="mt-2 pt-2 border-top" onsubmit="return confirm('Delete this Payable entry? If it is a Blood Purchase entry with untouched bags, those bags will also be removed from Stock.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete_supplier_expense">
                    <input type="hidden" name="expense_id" id="plExpDelId" value="">
                    <input type="hidden" name="party_key" id="plExpDelPartyKey" value="">
                    <input type="hidden" name="return_party" id="plExpDelRetParty" value="">
                    <input type="hidden" name="return_mode" id="plExpDelRetMode" value="party">
                    <button type="submit" class="btn btn-sm btn-outline-danger w-100 fw-semibold"><i class="bi bi-trash me-1"></i>Delete This Payable Entry</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Edit / Delete Receivable Entry Modal -->
<div class="modal fade bbms-no-print" id="plEditRecModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2 bg-light">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-pencil-square me-1"></i>Edit Receivable Entry (<span id="plRecEditCode"></span>)</h6>
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form method="post" id="plRecEditForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="update_receivable_invoice">
                    <input type="hidden" name="invoice_id" id="plRecEditId" value="">
                    <input type="hidden" name="return_party" id="plRecEditRetParty" value="">
                    <input type="hidden" name="return_mode" id="plRecEditRetMode" value="party">
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-1">Amount (PKR)</label>
                            <input type="number" step="0.01" min="0" name="new_amount" id="plRecEditAmt" class="form-control form-control-sm fw-bold" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-1">Date (DD/MM/YYYY)</label>
                            <input type="text" data-pk-date="1" name="new_date" id="plRecEditDate" class="form-control form-control-sm" required>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold mb-1">Description / Note</label>
                        <input type="text" name="new_description" id="plRecEditDesc" class="form-control form-control-sm" placeholder="Reason / Note">
                    </div>
                    <div class="d-flex justify-content-end gap-2 mt-3 pt-2 border-top">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-sm btn-dark fw-semibold"><i class="bi bi-save me-1"></i>Save Changes</button>
                    </div>
                </form>
                <form method="post" id="plRecDelForm" class="mt-2 pt-2 border-top d-none" onsubmit="return confirm('Delete this Receivable / Note entry permanently?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete_receivable_invoice">
                    <input type="hidden" name="invoice_id" id="plRecDelId" value="">
                    <input type="hidden" name="return_party" id="plRecDelRetParty" value="">
                    <input type="hidden" name="return_mode" id="plRecDelRetMode" value="party">
                    <button type="submit" class="btn btn-sm btn-outline-danger w-100 fw-semibold"><i class="bi bi-trash me-1"></i>Delete This Entry</button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const recModEl = document.getElementById("plEditRecModal");
    if (recModEl && window.bootstrap) {
        const recMod = new bootstrap.Modal(recModEl);
        document.querySelectorAll(".pl-btn-edit-rec").forEach(function(btn){
            btn.addEventListener("click", function(){
                const id = btn.getAttribute("data-id") || "";
                const retParty = btn.getAttribute("data-return-party") || "";
                const retMode = btn.getAttribute("data-return-mode") || "party";
                const paid = parseFloat(btn.getAttribute("data-paid") || "0");
                const hasIssue = btn.getAttribute("data-has-issue") === "1";
                document.getElementById("plRecEditId").value = id;
                document.getElementById("plRecEditCode").textContent = btn.getAttribute("data-code") || "";
                document.getElementById("plRecEditAmt").value = btn.getAttribute("data-amount") || "0";
                document.getElementById("plRecEditDate").value = btn.getAttribute("data-date") || "";
                document.getElementById("plRecEditDesc").value = btn.getAttribute("data-notes") || "";
                document.getElementById("plRecEditRetParty").value = retParty;
                document.getElementById("plRecEditRetMode").value = retMode;
                const delForm = document.getElementById("plRecDelForm");
                if (delForm) {
                    const canDel = (!hasIssue && paid <= 0.009);
                    delForm.classList.toggle("d-none", !canDel);
                    if (canDel) {
                        document.getElementById("plRecDelId").value = id;
                        document.getElementById("plRecDelRetParty").value = retParty;
                        document.getElementById("plRecDelRetMode").value = retMode;
                    }
                }
                recMod.show();
            });
        });
    }
    const khType = document.getElementById("plKhataEntryType");
    const khAmt = document.getElementById("plKhataEntryAmt");
    const khAmtWrap = document.getElementById("plKhataEntryAmtWrap");
    const khDesc = document.getElementById("plKhataEntryDesc");
    if (khType && khAmt && khDesc) {
        function syncKhType() {
            const isNote = (khType.value === "note");
            if (khAmtWrap) khAmtWrap.classList.toggle("d-none", isNote);
            if (isNote) {
                khAmt.value = "0";
                khAmt.removeAttribute("required");
                khDesc.setAttribute("required", "required");
                khDesc.placeholder = "Write Note / Message / Reminder *";
            } else {
                khAmt.setAttribute("required", "required");
                if (khAmt.value === "0") khAmt.value = "";
                khDesc.removeAttribute("required");
                khDesc.placeholder = "Reason / Opening balance / Note";
            }
        }
        khType.addEventListener("change", syncKhType);
        syncKhType();
    }
    const expModEl = document.getElementById("plEditExpModal");
    if (expModEl && window.bootstrap) {
        const expMod = new bootstrap.Modal(expModEl);
        document.querySelectorAll(".pl-btn-edit-exp").forEach(function(btn){
            btn.addEventListener("click", function(){
                document.getElementById("plExpEditId").value = btn.getAttribute("data-id") || "";
                document.getElementById("plExpEditCode").textContent = btn.getAttribute("data-code") || "";
                document.getElementById("plExpEditVendor").value = btn.getAttribute("data-vendor") || "";
                document.getElementById("plExpEditAmt").value = btn.getAttribute("data-amount") || "";
                document.getElementById("plExpEditMethod").value = btn.getAttribute("data-method") || "Cash";
                document.getElementById("plExpEditPartyKey").value = btn.getAttribute("data-party-key") || "";
                document.getElementById("plExpEditRetParty").value = btn.getAttribute("data-return-party") || "";
                document.getElementById("plExpEditRetMode").value = btn.getAttribute("data-return-mode") || "party";
                if (document.getElementById("plExpDelId")) {
                    document.getElementById("plExpDelId").value = btn.getAttribute("data-id") || "";
                    document.getElementById("plExpDelPartyKey").value = btn.getAttribute("data-party-key") || "";
                    document.getElementById("plExpDelRetParty").value = btn.getAttribute("data-return-party") || "";
                    document.getElementById("plExpDelRetMode").value = btn.getAttribute("data-return-mode") || "party";
                }
                const payForm = document.getElementById("plExpPayForm");
                if (payForm) {
                    const isDue = btn.getAttribute("data-is-due") === "1";
                    payForm.classList.toggle("d-none", !isDue);
                    if (isDue) {
                        const amtVal = btn.getAttribute("data-amount") || "";
                        document.getElementById("plExpPayId").value = btn.getAttribute("data-id") || "";
                        document.getElementById("plExpPayPartyKey").value = btn.getAttribute("data-party-key") || "";
                        document.getElementById("plExpPayRetParty").value = btn.getAttribute("data-return-party") || "";
                        document.getElementById("plExpPayRetMode").value = btn.getAttribute("data-return-mode") || "party";
                        const payAmtEl = document.getElementById("plExpPayAmt");
                        payAmtEl.value = amtVal;
                        payAmtEl.setAttribute("max", amtVal);
                        document.getElementById("plExpPayNote").value = "";
                    }
                }
                expMod.show();
            });
        });
    }
    const jumpSel = document.getElementById("plUnifiedJump");
    if (jumpSel) {
        jumpSel.addEventListener("change", function(){
            if (this.value) window.location.href = this.value;
        });
    }
    const liveFilter = document.getElementById("plLiveFilter");
    const tbl = document.getElementById("plUnifiedTable");
    const countEl = document.getElementById("plPartyCount");
    if (liveFilter && tbl) {
        liveFilter.addEventListener("input", function(){
            const q = this.value.trim().toLowerCase();
            let shown = 0;
            tbl.querySelectorAll("tr.pl-party-row").forEach(function(tr){
                const ok = !q || (tr.getAttribute("data-search") || "").indexOf(q) !== -1;
                tr.style.display = ok ? "" : "none";
                if (ok) shown++;
            });
            if (countEl) countEl.textContent = shown + " " + (countEl.getAttribute("data-unit") || "Parties");
        });
    }
    const manType = document.getElementById("plManualType");
    const manAmtWrap = document.getElementById("plManualAmtWrap");
    const manDescWrap = document.getElementById("plManualDescWrap");
    if (manType && manAmtWrap && manDescWrap) {
        function syncMan() {
            const hide = (manType.value === "none");
            manAmtWrap.classList.toggle("d-none", hide);
            manDescWrap.classList.toggle("d-none", hide);
        }
        manType.addEventListener("change", syncMan);
        syncMan();
    }
    const paneRec = document.getElementById("plPaneRec");
    const panePay = document.getElementById("plPanePay");
    const paneCombined = document.getElementById("plPaneCombined");
    const tabCards = document.querySelectorAll(".pl-pane-card[data-pane-target]");
    if (tabCards.length && paneRec && panePay) {
        function setPane(target) {
            tabCards.forEach(function(c){
                c.classList.toggle("is-active", c.getAttribute("data-pane-target") === target);
            });
            paneRec.classList.toggle("d-none", target === "pay");
            panePay.classList.toggle("d-none", target === "rec");
            if (paneCombined) paneCombined.classList.toggle("d-none", target !== "all");
        }
        tabCards.forEach(function(c){
            c.addEventListener("click", function(){ setPane(c.getAttribute("data-pane-target")); });
            c.addEventListener("keydown", function(e){
                if (e.key === "Enter" || e.key === " ") { e.preventDefault(); setPane(c.getAttribute("data-pane-target")); }
            });
        });
    }
    const btnAddKhata = document.getElementById("btnToggleAddKhata");
    const addKhataPanel = document.getElementById("plAddKhataPanel");
    const btnPatHist = document.getElementById("btnTogglePartyHistory");
    const patHistPanel = document.getElementById("plPaneHistory");
    if (btnAddKhata && addKhataPanel) {
        btnAddKhata.addEventListener("click", function(){
            const isNowHidden = addKhataPanel.classList.toggle("d-none");
            btnAddKhata.classList.toggle("btn-dark", !isNowHidden);
            btnAddKhata.classList.toggle("btn-outline-dark", isNowHidden);
            if (!isNowHidden && patHistPanel && !patHistPanel.classList.contains("d-none")) {
                patHistPanel.classList.add("d-none");
                if (btnPatHist) {
                    btnPatHist.classList.remove("btn-primary");
                    btnPatHist.classList.add("btn-outline-primary");
                }
            }
        });
    }
    if (btnPatHist && patHistPanel) {
        btnPatHist.addEventListener("click", function(){
            const isNowHidden = patHistPanel.classList.toggle("d-none");
            btnPatHist.classList.toggle("btn-primary", !isNowHidden);
            btnPatHist.classList.toggle("btn-outline-primary", isNowHidden);
            if (!isNowHidden && addKhataPanel && !addKhataPanel.classList.contains("d-none")) {
                addKhataPanel.classList.add("d-none");
                if (btnAddKhata) {
                    btnAddKhata.classList.remove("btn-dark");
                    btnAddKhata.classList.add("btn-outline-dark");
                }
            }
        });
    }
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
