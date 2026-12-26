<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('issues.view');

bbms_simple_defaults_ensure();
bbms_consumables_ensure();
bbms_staff_sheet_ensure();

$uid = (int)current_user()['id'];
$todayStr = date('Y-m-d');
$viewDate = bbms_parse_date((string)($_GET['date'] ?? ''), $todayStr) ?: $todayStr;

$parseConsPost = function ($rawArr): array {
    $map = [];
    $parts = [];
    if (!is_array($rawArr)) {
        return ['map' => [], 'text' => ''];
    }
    foreach ($rawArr as $cidRaw => $qtyRaw) {
        $cid = (int)$cidRaw;
        $qty = max(0, (int)$qtyRaw);
        if ($cid <= 0 || $qty <= 0) {
            continue;
        }
        $row = db_fetch_one("SELECT item_name FROM consumable_items WHERE id = ? LIMIT 1", [$cid], 'i');
        $lbl = $row ? trim(str_ireplace(' Kit', '', (string)$row['item_name'])) : ('Item #' . $cid);
        $map[$cid] = $qty;
        $parts[] = $lbl . ' x' . $qty;
    }
    return ['map' => $map, 'text' => mb_substr(implode(', ', $parts), 0, 250)];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $retDate = bbms_parse_date((string)($_POST['ret_date'] ?? $viewDate), $viewDate) ?: $viewDate;
    $retTo = trim((string)($_POST['ret_to'] ?? ''));
    $backUrl = match ($retTo) {
        'due_list' => 'pages/staff_history.php?view=due',
        'expenses' => 'pages/staff_history.php?view=expenses',
        'history' => 'pages/staff_history.php',
        default => 'pages/staff_sheet.php?date=' . urlencode($retDate),
    };

    try {
        $targetDate = bbms_parse_date((string)($_POST['sheet_date'] ?? $_POST['expense_date'] ?? $retDate), $retDate) ?: $retDate;
        $sheetRow = bbms_staff_get_or_init_sheet($targetDate, $uid, false);
        $isLocked = !empty($sheetRow['is_locked']);

        $mutatingActions = [
            'sync_live_opening', 'carry_prev_opening', 'save_opening_manual',
            'add_staff_entry', 'edit_staff_entry', 'void_staff_entry',
            'add_staff_expense', 'edit_staff_expense', 'void_staff_expense',
        ];
        if (in_array($action, $mutatingActions, true) && $isLocked && !is_admin()) {
            throw new RuntimeException('Staff Sheet for ' . format_date($targetDate) . ' is LOCKED. Contact Admin to unlock.');
        }

        if ($action === 'lock_staff_sheet') {
            $sum = bbms_staff_get_summary($targetDate, $uid);
            $stLock = $sum['totals'] ?? [];
            $lockerName = (string)(current_user()['full_name'] ?? current_user()['username'] ?? 'Staff');
            $recByName = mb_substr(trim((string)($_POST['received_by_name'] ?? '')), 0, 120);
            $recAmtRaw = trim((string)($_POST['received_amount'] ?? ''));
            $recAmt = ($recAmtRaw !== '' && is_numeric($recAmtRaw))
                ? round(max(0.0, (float)$recAmtRaw), 2)
                : round((float)($stLock['final_cash'] ?? 0), 2);
            db_exec(
                "UPDATE staff_manual_sheets SET is_locked = 1, locked_by = ?, locked_at = NOW(), received_by_name = ?, received_amount = ? WHERE sheet_date = ?",
                [$lockerName, $recByName !== '' ? $recByName : null, $recAmt, $targetDate],
                'ssds'
            );
            $recInfo = $recByName !== '' ? " | Received by {$recByName}: " . format_money($recAmt) : '';
            set_flash('success', 'Staff Sheet for ' . format_date($targetDate) . ' is now LOCKED (Final Cash in Hand: ' . format_money($stLock['final_cash'] ?? 0) . $recInfo . ').');
        } elseif ($action === 'unlock_staff_sheet') {
            if (!is_admin()) {
                throw new RuntimeException('Only Admin can unlock a locked Staff Sheet.');
            }
            db_exec(
                "UPDATE staff_manual_sheets SET is_locked = 0, locked_by = NULL, locked_at = NULL WHERE sheet_date = ?",
                [$targetDate],
                's'
            );
            set_flash('info', 'Staff Sheet for ' . format_date($targetDate) . ' has been unlocked by Admin.');
        } elseif ($action === 'sync_live_opening') {
            bbms_staff_get_or_init_sheet($targetDate, $uid, true);
            set_flash('success', 'Opening Stock & Consumables synced (read-only) from current live stock for ' . format_date($targetDate) . '. Main stock untouched.');
        } elseif ($action === 'carry_prev_opening') {
            $prevDate = date('Y-m-d', strtotime($targetDate . ' -1 day'));
            $prevExists = db_fetch_one("SELECT id FROM staff_manual_sheets WHERE sheet_date = ? LIMIT 1", [$prevDate], 's');
            if (!$prevExists) {
                throw new RuntimeException('No Staff Manual Sheet found for ' . format_date($prevDate) . ' to carry over.');
            }
            $prevSum = bbms_staff_get_summary($prevDate, $uid);
            $prevClose = $prevSum['close_snap'] ?? ['groups' => [], 'ffp' => 0, 'total_ready' => 0];
            $prevCons = [];
            foreach ($prevSum['cons_chart'] ?? [] as $pc) {
                $prevCons[] = [
                    'id' => (int)$pc['id'],
                    'item_name' => (string)$pc['item_name'],
                    'unit_label' => (string)$pc['unit_label'],
                    'open' => (int)$pc['close'],
                ];
            }
            $prevFinalCash = max(0.0, round((float)($prevSum['totals']['final_cash'] ?? 0), 2));
            db_exec(
                "UPDATE staff_manual_sheets SET opening_cash = ?, opening_stock_json = ?, opening_cons_json = ? WHERE sheet_date = ?",
                [
                    $prevFinalCash,
                    json_encode($prevClose, JSON_UNESCAPED_UNICODE),
                    json_encode($prevCons, JSON_UNESCAPED_UNICODE),
                    $targetDate,
                ]
            );
            set_flash('success', 'Carried over Closing Stock, Consumables & Cash (' . format_money($prevFinalCash) . ') from ' . format_date($prevDate) . '.');
        } elseif ($action === 'save_opening_manual') {
            $openCash = max(0.0, round((float)($_POST['opening_cash'] ?? 0), 2));
            $openGroupsPost = $_POST['open_bg'] ?? [];
            $newStock = ['groups' => [], 'ffp' => max(0, (int)($_POST['open_ffp'] ?? 0)), 'total_ready' => 0];
            $sumR = 0;
            foreach (get_blood_groups() as $bg) {
                $v = max(0, (int)($openGroupsPost[$bg] ?? 0));
                $newStock['groups'][$bg] = $v;
                $sumR += $v;
            }
            $newStock['total_ready'] = $sumR + $newStock['ffp'];

            $oldCons = json_decode((string)($sheetRow['opening_cons_json'] ?? ''), true) ?: bbms_staff_capture_live_consumables_open();
            $consPost = $_POST['open_cons'] ?? [];
            $newCons = [];
            foreach ($oldCons as $oc) {
                $cid = (int)($oc['id'] ?? 0);
                if ($cid <= 0) {
                    continue;
                }
                $newCons[] = [
                    'id' => $cid,
                    'item_name' => (string)$oc['item_name'],
                    'unit_label' => (string)($oc['unit_label'] ?? 'Pcs'),
                    'open' => max(0, (int)($consPost[$cid] ?? $oc['open'] ?? 0)),
                ];
            }
            db_exec(
                "UPDATE staff_manual_sheets SET opening_cash = ?, opening_stock_json = ?, opening_cons_json = ? WHERE sheet_date = ?",
                [$openCash, json_encode($newStock, JSON_UNESCAPED_UNICODE), json_encode($newCons, JSON_UNESCAPED_UNICODE), $targetDate]
            );
            set_flash('success', 'Staff Sheet Opening Cash & Stock updated (isolated to Staff Sheet only).');
        } elseif ($action === 'add_staff_entry') {
            $entryType = (string)($_POST['entry_type'] ?? 'OUT');
            if (!in_array($entryType, ['OUT', 'IN', 'BLEED', 'DISC', 'DUE_REC', 'SEP', 'CONS_IN'], true)) {
                $entryType = 'OUT';
            }
            $slipNo = trim((string)($_POST['slip_no'] ?? ''));
            $partyName = trim((string)($_POST['party_name'] ?? ''));
            $hospRef = trim((string)($_POST['hospital_ref'] ?? ''));
            $bg = trim((string)($_POST['blood_group'] ?? ''));
            $comp = trim((string)($_POST['component'] ?? 'WB'));
            $bagNo = trim((string)($_POST['bag_no'] ?? ''));
            $qty = max(0, (int)($_POST['qty'] ?? 1));
            $payStat = (string)($_POST['payment_status'] ?? 'Paid');
            if (!in_array($payStat, ['Paid', 'Online', 'Due', 'Partial'], true)) {
                $payStat = 'Paid';
            }
            $billedAmt = max(0.0, round((float)($_POST['billed_amount'] ?? 0), 2));
            $recAmt = max(0.0, round((float)($_POST['received_amount'] ?? 0), 2));
            $dueAmt = max(0.0, round((float)($_POST['due_amount'] ?? 0), 2));
            $cashOutAmt = max(0.0, round((float)($_POST['cash_out_amount'] ?? 0), 2));
            $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 250);

            if ($slipNo === '') {
                $m = db_fetch_one("SELECT MAX(CAST(slip_no AS UNSIGNED)) AS mx FROM staff_manual_entries WHERE is_deleted = 0 AND sheet_date = ?", [$targetDate], 's');
                $slipNo = (string)(((int)($m['mx'] ?? 0)) + 1);
            }
            if ($partyName === '') {
                if ($entryType === 'DISC') {
                    $partyName = 'Expired / Wastage Discard';
                } elseif ($entryType === 'SEP') {
                    $partyName = 'Component Separation';
                } elseif ($entryType === 'CONS_IN') {
                    $partyName = 'Consumable Stock In';
                } else {
                    throw new RuntimeException('Patient / Party / Source name is required.');
                }
            }

            if ($entryType === 'DISC') {
                $billedAmt = 0.0;
                $recAmt = 0.0;
                $dueAmt = 0.0;
                $cashOutAmt = 0.0;
                $payStat = 'Paid';
            } elseif (in_array($entryType, ['CONS_IN', 'BLEED', 'SEP'], true)) {
                $qty = 0;
                $bg = '';
                $comp = '-';
            } elseif ($entryType === 'DUE_REC') {
                $qty = 0;
                $bg = '';
                $comp = '-';
                $billedAmt = 0.0;
                $dueAmt = 0.0;
                $cashOutAmt = 0.0;
                if (!in_array($payStat, ['Paid', 'Online'], true)) {
                    $payStat = 'Paid';
                }
                if ($recAmt <= 0) {
                    throw new RuntimeException('Received amount must be greater than zero for Due Receive.');
                }
            } else {
                if ($payStat === 'Paid' || $payStat === 'Online') {
                    $dueAmt = 0.0;
                    if ($recAmt <= 0 && $billedAmt > 0) {
                        $recAmt = $billedAmt;
                    }
                    $billedAmt = $billedAmt > 0 ? $billedAmt : $recAmt;
                } elseif ($payStat === 'Due') {
                    $recAmt = 0.0;
                    if ($dueAmt <= 0 && $billedAmt > 0) {
                        $dueAmt = $billedAmt;
                    }
                    $billedAmt = $billedAmt > 0 ? $billedAmt : $dueAmt;
                } else {
                    if ($dueAmt <= 0 && $billedAmt > $recAmt) {
                        $dueAmt = round($billedAmt - $recAmt, 2);
                    }
                    $billedAmt = round($recAmt + $dueAmt, 2);
                }
            }

            $consParsed = $parseConsPost($_POST['cons_qty'] ?? []);
            $consJson = !empty($consParsed['map']) ? json_encode($consParsed['map'], JSON_UNESCAPED_UNICODE) : null;
            $consTxt = trim((string)($_POST['consumables_text'] ?? ''));
            if ($consTxt === '') {
                $consTxt = $consParsed['text'];
            } elseif ($consParsed['text'] !== '' && stripos($consTxt, $consParsed['text']) === false) {
                $consTxt = mb_substr($consParsed['text'] . ' | ' . $consTxt, 0, 250);
            }

            $entryDt = ($targetDate === $todayStr) ? date('Y-m-d H:i:s') : ($targetDate . ' ' . date('H:i:s'));
            db_insert(
                "INSERT INTO staff_manual_entries
                    (sheet_date, entry_datetime, slip_no, entry_type, party_name, hospital_ref, blood_group, component, bag_no, qty, consumables_json, consumables_text, payment_status, billed_amount, received_amount, due_amount, cash_out_amount, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$targetDate, $entryDt, $slipNo, $entryType, $partyName, $hospRef, $bg, $comp, $bagNo, $qty, $consJson, $consTxt, $payStat, $billedAmt, $recAmt, $dueAmt, $cashOutAmt, $notes, $uid]
            );
            set_flash('success', "Staff Sheet Slip #{$slipNo} ({$entryType} - {$partyName}) saved on manual sheet.");
        } elseif ($action === 'collect_staff_due') {
            $eid = (int)($_POST['entry_id'] ?? 0);
            $row = db_fetch_one("SELECT * FROM staff_manual_entries WHERE id = ? AND is_deleted = 0", [$eid], 'i');
            if (!$row) {
                throw new RuntimeException('Staff sheet entry not found.');
            }
            $remDue = (float)$row['due_amount'];
            if ($remDue <= 0.009) {
                throw new RuntimeException('No due remaining on this entry.');
            }
            $collect = round((float)($_POST['collect_amount'] ?? 0), 2);
            if ($collect <= 0 || $collect > $remDue + 0.01) {
                throw new RuntimeException('Collect amount must be between 0.01 and ' . format_money($remDue) . '.');
            }
            $collectMode = (($_POST['collect_mode'] ?? 'Paid') === 'Online') ? 'Online' : 'Paid';
            $collectDate = bbms_parse_date((string)($_POST['collect_date'] ?? $todayStr), $todayStr) ?: $todayStr;

            $colSheet = bbms_staff_get_or_init_sheet($collectDate, $uid, false);
            if (!empty($colSheet['is_locked']) && !is_admin()) {
                throw new RuntimeException('Target date ' . format_date($collectDate) . ' Staff Sheet is locked.');
            }

            $newDue = round(max(0.0, $remDue - $collect), 2);
            $sameDay = ($row['sheet_date'] === $collectDate) && ($collectMode === 'Paid' || $row['payment_status'] === 'Online' || (float)$row['received_amount'] == 0.0);

            db_begin();
            try {
                if ($sameDay) {
                    $newRec = round((float)$row['received_amount'] + $collect, 2);
                    $newStat = ($newDue <= 0.009) ? $collectMode : 'Partial';
                    db_exec(
                        "UPDATE staff_manual_entries SET received_amount = ?, due_amount = ?, payment_status = ? WHERE id = ?",
                        [$newRec, $newDue, $newStat, $eid],
                        'ddsi'
                    );
                } else {
                    $newStat = ($newDue <= 0.009) ? 'Paid' : 'Partial';
                    $notePart = 'Due ' . format_money($collect) . ' collected on ' . format_date($collectDate) . ' (' . ($collectMode === 'Online' ? 'Online' : 'Cash') . ')';
                    $mergedNotes = trim((string)($row['notes'] ?? ''));
                    $mergedNotes = mb_substr($mergedNotes !== '' ? ($mergedNotes . ' | ' . $notePart) : $notePart, 0, 250);
                    db_exec(
                        "UPDATE staff_manual_entries SET due_amount = ?, payment_status = ?, notes = ? WHERE id = ?",
                        [$newDue, $newStat, $mergedNotes, $eid],
                        'dssi'
                    );
                    $recDt = ($collectDate === $todayStr) ? date('Y-m-d H:i:s') : ($collectDate . ' ' . date('H:i:s'));
                    $recSlip = 'DUE-' . $row['slip_no'];
                    $recNotes = mb_substr('Due recovery for ' . format_date($row['sheet_date']) . ' Slip #' . $row['slip_no'], 0, 250);
                    db_insert(
                        "INSERT INTO staff_manual_entries
                            (sheet_date, entry_datetime, slip_no, entry_type, party_name, hospital_ref, blood_group, component, bag_no, qty, payment_status, billed_amount, received_amount, due_amount, cash_out_amount, notes, created_by)
                         VALUES (?, ?, ?, 'DUE_REC', ?, ?, '', '-', '', 0, ?, 0.00, ?, 0.00, 0.00, ?, ?)",
                        [$collectDate, $recDt, $recSlip, $row['party_name'], $row['hospital_ref'], $collectMode, $collect, $recNotes, $uid]
                    );
                }
                db_commit();
            } catch (Throwable $ex) {
                db_rollback();
                throw $ex;
            }
            set_flash('success', 'Collected ' . format_money($collect) . " ({$collectMode}) for Slip #{$row['slip_no']} ({$row['party_name']}).");
        } elseif ($action === 'edit_staff_entry') {
            $eid = (int)($_POST['entry_id'] ?? 0);
            $old = db_fetch_one("SELECT * FROM staff_manual_entries WHERE id = ? AND is_deleted = 0", [$eid], 'i');
            if (!$old) {
                throw new RuntimeException('Staff sheet entry not found.');
            }
            $origSheet = bbms_staff_get_or_init_sheet((string)$old['sheet_date'], $uid, false);
            if (!empty($origSheet['is_locked']) && !is_admin()) {
                throw new RuntimeException('Staff Sheet for ' . format_date((string)$old['sheet_date']) . ' is locked.');
            }

            $slipNo = trim((string)($_POST['slip_no'] ?? $old['slip_no']));
            $entryType = (string)($_POST['entry_type'] ?? $old['entry_type']);
            if (!in_array($entryType, ['OUT', 'IN', 'BLEED', 'DISC', 'DUE_REC', 'SEP', 'CONS_IN'], true)) {
                $entryType = (string)$old['entry_type'];
            }
            $partyName = trim((string)($_POST['party_name'] ?? ''));
            $hospRef = trim((string)($_POST['hospital_ref'] ?? ''));
            $bg = trim((string)($_POST['blood_group'] ?? ''));
            $comp = trim((string)($_POST['component'] ?? 'WB'));
            $bagNo = trim((string)($_POST['bag_no'] ?? ''));
            $qty = max(0, (int)($_POST['qty'] ?? 0));
            $payStat = (string)($_POST['payment_status'] ?? 'Paid');
            if (!in_array($payStat, ['Paid', 'Online', 'Due', 'Partial'], true)) {
                $payStat = 'Paid';
            }
            $billedAmt = max(0.0, round((float)($_POST['billed_amount'] ?? 0), 2));
            $recAmt = max(0.0, round((float)($_POST['received_amount'] ?? 0), 2));
            $dueAmt = max(0.0, round((float)($_POST['due_amount'] ?? 0), 2));
            $cashOutAmt = max(0.0, round((float)($_POST['cash_out_amount'] ?? 0), 2));
            $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 250);
            $consTxt = mb_substr(trim((string)($_POST['consumables_text'] ?? '')), 0, 250);

            if ($partyName === '') {
                throw new RuntimeException('Patient / Party / Source name is required.');
            }
            if ($payStat === 'Paid' || $payStat === 'Online') {
                $dueAmt = 0.0;
                $billedAmt = $billedAmt > 0 ? $billedAmt : $recAmt;
            } elseif ($payStat === 'Due') {
                $recAmt = 0.0;
                if ($dueAmt <= 0 && $billedAmt > 0) {
                    $dueAmt = $billedAmt;
                }
                $billedAmt = $billedAmt > 0 ? $billedAmt : $dueAmt;
            } else {
                $billedAmt = round($recAmt + $dueAmt, 2);
            }
            if ($entryType === 'DUE_REC') {
                $billedAmt = 0.0;
                $dueAmt = 0.0;
            }

            db_exec(
                "UPDATE staff_manual_entries
                 SET slip_no = ?, entry_type = ?, party_name = ?, hospital_ref = ?, blood_group = ?, component = ?, bag_no = ?, qty = ?, consumables_text = ?, payment_status = ?, billed_amount = ?, received_amount = ?, due_amount = ?, cash_out_amount = ?, notes = ?
                 WHERE id = ?",
                [$slipNo, $entryType, $partyName, $hospRef, $bg, $comp, $bagNo, $qty, $consTxt, $payStat, $billedAmt, $recAmt, $dueAmt, $cashOutAmt, $notes, $eid]
            );
            set_flash('success', "Staff Sheet Slip #{$slipNo} updated.");
        } elseif ($action === 'void_staff_entry') {
            $eid = (int)($_POST['entry_id'] ?? 0);
            $old = db_fetch_one("SELECT * FROM staff_manual_entries WHERE id = ? AND is_deleted = 0", [$eid], 'i');
            if (!$old) {
                throw new RuntimeException('Entry not found.');
            }
            $origSheet = bbms_staff_get_or_init_sheet((string)$old['sheet_date'], $uid, false);
            if (!empty($origSheet['is_locked']) && !is_admin()) {
                throw new RuntimeException('Staff Sheet for ' . format_date((string)$old['sheet_date']) . ' is locked.');
            }
            db_exec("UPDATE staff_manual_entries SET is_deleted = 1 WHERE id = ?", [$eid], 'i');
            set_flash('info', "Staff Sheet Slip #{$old['slip_no']} removed from manual sheet.");
        } elseif ($action === 'add_staff_expense') {
            $desc = trim((string)($_POST['exp_description'] ?? ''));
            $amt = round((float)($_POST['exp_amount'] ?? 0), 2);
            $expStat = (string)($_POST['exp_payment_status'] ?? 'Paid');
            if (!in_array($expStat, ['Paid', 'Online', 'Due'], true)) {
                $expStat = 'Paid';
            }
            if ($desc === '' || $amt <= 0) {
                throw new RuntimeException('Expense description and amount > 0 are required.');
            }
            $expDt = ($targetDate === $todayStr) ? date('Y-m-d H:i:s') : ($targetDate . ' ' . date('H:i:s'));
            db_insert(
                "INSERT INTO staff_manual_expenses (expense_date, expense_datetime, description, amount, payment_status, created_by)
                 VALUES (?, ?, ?, ?, ?, ?)",
                [$targetDate, $expDt, $desc, $amt, $expStat, $uid]
            );
            set_flash('success', 'Staff expense "' . $desc . '" (' . format_money($amt) . ' — ' . $expStat . ') added.');
        } elseif ($action === 'edit_staff_expense') {
            $exId = (int)($_POST['expense_id'] ?? 0);
            $oldEx = db_fetch_one("SELECT * FROM staff_manual_expenses WHERE id = ? AND is_deleted = 0", [$exId], 'i');
            if (!$oldEx) {
                throw new RuntimeException('Expense not found.');
            }
            $origSheet = bbms_staff_get_or_init_sheet((string)$oldEx['expense_date'], $uid, false);
            if (!empty($origSheet['is_locked']) && !is_admin()) {
                throw new RuntimeException('Staff Sheet for ' . format_date((string)$oldEx['expense_date']) . ' is locked.');
            }
            $desc = trim((string)($_POST['exp_description'] ?? ''));
            $amt = round((float)($_POST['exp_amount'] ?? 0), 2);
            $expStat = (string)($_POST['exp_payment_status'] ?? 'Paid');
            if (!in_array($expStat, ['Paid', 'Online', 'Due'], true)) {
                $expStat = 'Paid';
            }
            if ($desc === '' || $amt <= 0) {
                throw new RuntimeException('Expense description and valid amount are required.');
            }
            db_exec(
                "UPDATE staff_manual_expenses SET description = ?, amount = ?, payment_status = ? WHERE id = ?",
                [$desc, $amt, $expStat, $exId],
                'sdsi'
            );
            set_flash('success', 'Staff expense updated.');
        } elseif ($action === 'pay_staff_expense_due') {
            $exId = (int)($_POST['expense_id'] ?? 0);
            $rowEx = db_fetch_one("SELECT * FROM staff_manual_expenses WHERE id = ? AND is_deleted = 0", [$exId], 'i');
            if (!$rowEx || ($rowEx['payment_status'] ?? '') !== 'Due') {
                throw new RuntimeException('Due expense not found.');
            }
            $payMode = (($_POST['payout_mode'] ?? 'Paid') === 'Online') ? 'Online' : 'Paid';
            $payDate = bbms_parse_date((string)($_POST['payout_date'] ?? $todayStr), $todayStr) ?: $todayStr;
            $targetSheet = bbms_staff_get_or_init_sheet($payDate, $uid, false);
            if (!empty($targetSheet['is_locked']) && !is_admin()) {
                throw new RuntimeException('Target date ' . format_date($payDate) . ' Staff Sheet is locked.');
            }
            $sameDayExp = ($rowEx['expense_date'] === $payDate);
            db_begin();
            try {
                if ($sameDayExp) {
                    db_exec("UPDATE staff_manual_expenses SET payment_status = ? WHERE id = ?", [$payMode, $exId], 'si');
                } else {
                    $settledNote = mb_substr($rowEx['description'] . ' [Paid ' . format_date($payDate) . ']', 0, 215);
                    db_exec("UPDATE staff_manual_expenses SET payment_status = 'Settled', description = ? WHERE id = ?", [$settledNote, $exId], 'si');
                    $newExpDt = ($payDate === $todayStr) ? date('Y-m-d H:i:s') : ($payDate . ' ' . date('H:i:s'));
                    $newDesc = mb_substr('Due Expense Paid (' . format_date($rowEx['expense_date']) . '): ' . $rowEx['description'], 0, 215);
                    db_insert(
                        "INSERT INTO staff_manual_expenses (expense_date, expense_datetime, description, amount, payment_status, created_by)
                         VALUES (?, ?, ?, ?, ?, ?)",
                        [$payDate, $newExpDt, $newDesc, (float)$rowEx['amount'], $payMode, $uid]
                    );
                }
                db_commit();
            } catch (Throwable $ex) {
                db_rollback();
                throw $ex;
            }
            set_flash('success', 'Due expense "' . $rowEx['description'] . '" (' . format_money($rowEx['amount']) . ') marked Paid (' . $payMode . ').');
        } elseif ($action === 'void_staff_expense') {
            $exId = (int)($_POST['expense_id'] ?? 0);
            $oldEx = db_fetch_one("SELECT * FROM staff_manual_expenses WHERE id = ? AND is_deleted = 0", [$exId], 'i');
            if (!$oldEx) {
                throw new RuntimeException('Expense not found.');
            }
            $origSheet = bbms_staff_get_or_init_sheet((string)$oldEx['expense_date'], $uid, false);
            if (!empty($origSheet['is_locked']) && !is_admin()) {
                throw new RuntimeException('Staff Sheet for ' . format_date((string)$oldEx['expense_date']) . ' is locked.');
            }
            db_exec("UPDATE staff_manual_expenses SET is_deleted = 1 WHERE id = ?", [$exId], 'i');
            set_flash('info', 'Staff expense removed.');
        }
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
    }

    redirect($backUrl);
}

$summary = bbms_staff_get_summary($viewDate, $uid);
$sheet = $summary['sheet'];
$openSnap = $summary['open_snap'];
$closeSnap = $summary['close_snap'];
$gm = $summary['group_movement'];
$consChart = $summary['cons_chart'];
$entries = $summary['entries'];
$expenses = $summary['expenses'];
$totals = $summary['totals'];
$nextSlipNo = $summary['next_slip_no'];

$isSheetLocked = !empty($sheet['is_locked']);
$adminUnlocked = ($isSheetLocked && is_admin() && (($_GET['admin_unlock'] ?? '') === '1'));
$isReadOnly = ($isSheetLocked && !$adminUnlocked);

if (($_GET['export'] ?? '') === 'csv') {
    $csvRows = [];
    foreach ($entries as $idx => $r) {
        $csvRows[] = [
            $idx + 1,
            date('h:i A', strtotime((string)$r['entry_datetime'])),
            $r['slip_no'],
            $r['entry_type'],
            $r['party_name'],
            $r['hospital_ref'],
            trim($r['blood_group'] . ' ' . $r['component']),
            $r['bag_no'],
            (int)$r['qty'],
            $r['consumables_text'],
            number_format((float)$r['billed_amount'], 2, '.', ''),
            $r['payment_status'],
            number_format((float)$r['received_amount'], 2, '.', ''),
            number_format((float)$r['due_amount'], 2, '.', ''),
            number_format((float)$r['cash_out_amount'], 2, '.', ''),
            $r['staff_name'],
        ];
    }
    stream_csv(
        'staff_manual_sheet_' . $viewDate . '.csv',
        ['#', 'Time', 'Slip #', 'Type', 'Patient/Party', 'Hospital/Ref', 'Group/Comp', 'Bag #', 'Qty', 'Consumables Used', 'Billed', 'Status', 'Received', 'Due', 'Cash Out', 'Staff'],
        $csvRows
    );
}

$centerTitle = bbms_center_title();
$prevDayYmd = date('Y-m-d', strtotime($viewDate . ' -1 day'));
$nextDayYmd = date('Y-m-d', strtotime($viewDate . ' +1 day'));
$prevDayExists = (bool)db_fetch_one("SELECT id FROM staff_manual_sheets WHERE sheet_date = ? LIMIT 1", [$prevDayYmd], 's');
$sheetFileSafe = preg_replace('/[^A-Za-z0-9_-]+/', '_', $viewDate);

$waLines = [
    '*' . $centerTitle . '*',
    'STAFF MANUAL REGISTER SHEET (' . format_date($viewDate) . ')',
    'Stock: Open ' . (int)$openSnap['total_ready'] . ' | In +' . (int)$totals['bags_in'] . ' | Out -' . (int)$totals['bags_out'] . ((int)$totals['bags_discarded'] > 0 ? ' | Discard -' . (int)$totals['bags_discarded'] : '') . ' | Ready ' . (int)$closeSnap['total_ready'],
    'Entries: ' . (int)$totals['entry_count'] . ' | Billed: ' . format_money($totals['sales_billed']) . ' | Cash In: ' . format_money($totals['cash_in']) . ((float)$totals['online_in'] > 0 ? ' | Online: ' . format_money($totals['online_in']) : ''),
    'Cash Out/Exp: ' . format_money($totals['total_cash_out']) . ' | Due: ' . format_money($totals['receivable_due']),
    'Final Cash in Hand: ' . format_money($totals['final_cash']),
];
$waMsg = implode("\n", $waLines);
$waHref = 'https://wa.me/?text=' . rawurlencode($waMsg);

$typeBadge = function (string $t): array {
    return match ($t) {
        'OUT' => ['bg-danger-subtle text-danger border border-danger-subtle', 'OUT'],
        'IN' => ['bg-primary-subtle text-primary border border-primary-subtle', 'IN / BUY'],
        'BLEED' => ['bg-dark-subtle text-dark border', 'BLEED'],
        'DISC' => ['bg-secondary-subtle text-dark border', 'DISC'],
        'DUE_REC' => ['bg-success-subtle text-success border border-success-subtle', 'DUE REC'],
        'SEP' => ['bg-info-subtle text-info-emphasis border border-info-subtle', 'SEP ONLY'],
        'CONS_IN' => ['bg-warning-subtle text-dark border border-warning-subtle', 'CONS +'],
        default => ['bg-light text-dark border', $t],
    };
};

$page_title = 'Manual Sheet (مینوئل شیٹ)';
$page_subtitle = 'Isolated Staff Shift Register — Stock, Consumables, Entries, Due List, Expenses & Cash Summary (Main Software Untouched)';
$breadcrumbs = [['label' => 'Manual Sheet']];
$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<a href="' . e(url('pages/staff_sheet.php?date=' . urlencode($viewDate) . '&export=csv')) . '" class="btn btn-sm btn-outline-success"><i class="bi bi-file-earmark-spreadsheet me-1"></i>CSV</a>'
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark fw-semibold"><i class="bi bi-printer me-1"></i>Print Sheet</button>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>
<style>
@page { size: A4 portrait; margin: 6mm 6mm; }
@media print {
    html, body { font-size: 9px !important; background: #fff !important; color: #000 !important; -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
    .bbms-shell, .bbms-main, .bbms-content { display: block !important; margin: 0 !important; padding: 0 !important; animation: none !important; opacity: 1 !important; transform: none !important; }
    .bbms-card { box-shadow: none !important; border-color: #000 !important; margin-bottom: 4px !important; page-break-inside: avoid; break-inside: avoid; }
    #smPrintHeader, #smOpeningStrip, #smSectionLog, #smClosingStockStrip, #smSectionFinance { color: #000 !important; }
    #smSectionStock { display: none !important; }
    #smSectionFinance { display: flex !important; flex-wrap: nowrap !important; }
    #smSectionFinance > .col-md-6 { width: 50% !important; flex: 0 0 50% !important; max-width: 50% !important; }
    table th, table td { padding: 1.5px 3px !important; font-size: 8.2px !important; line-height: 1.2 !important; border-color: #000 !important; color: #000 !important; }
    .text-muted, .text-secondary, .text-danger, .text-primary, .text-success, .text-info-emphasis { color: #000 !important; }
    .badge { border: 1px solid #000 !important; color: #000 !important; background: #fff !important; font-size: 7.5px !important; padding: 1px 3px !important; }
    #smPrintSigs { margin-top: 8px !important; }
}
</style>

<!-- Manual Sheet Sub-Menu Bar (Sheet / Due List / Expense / All History) -->
<div class="d-flex flex-wrap gap-2 mb-2 bbms-no-print">
    <a href="<?= e(url('pages/staff_sheet.php?date=' . urlencode($viewDate))) ?>" class="btn btn-sm btn-primary fw-bold"><i class="bi bi-journal-check me-1"></i>Manual Sheet (انٹری شیٹ)</a>
    <a href="<?= e(url('pages/staff_history.php?view=due')) ?>" class="btn btn-sm btn-outline-danger fw-semibold"><i class="bi bi-exclamation-circle me-1"></i>Due List (بقایا)</a>
    <a href="<?= e(url('pages/staff_history.php?view=expenses')) ?>" class="btn btn-sm btn-outline-warning text-dark fw-semibold"><i class="bi bi-wallet2 me-1"></i>Expense (خرچہ)</a>
    <a href="<?= e(url('pages/staff_history.php')) ?>" class="btn btn-sm btn-outline-dark fw-semibold"><i class="bi bi-clock-history me-1"></i>All Entries / Search</a>
</div>

<!-- Date Bar & Lock Status -->
<div class="bbms-card p-2 px-3 mb-2 bbms-no-print">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="d-flex align-items-center flex-wrap gap-2">
            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle px-2 py-1">
                <i class="bi bi-shield-lock me-1"></i>Isolated Staff Register (Main Software Safe &amp; Untouched)
            </span>
            <?php if ($isSheetLocked): ?>
                <span class="badge bg-dark">LOCKED BY: <?= e($sheet['locked_by'] ?: 'Staff') ?></span>
                <?php if (is_admin() && !$adminUnlocked): ?>
                    <a href="<?= e(url('pages/staff_sheet.php?date=' . urlencode($viewDate) . '&admin_unlock=1')) ?>" class="btn btn-sm btn-outline-warning text-dark py-0 px-2">Admin Edit Mode</a>
                <?php elseif ($adminUnlocked): ?>
                    <a href="<?= e(url('pages/staff_sheet.php?date=' . urlencode($viewDate))) ?>" class="btn btn-sm btn-dark py-0 px-2">Lock View Back</a>
                <?php endif; ?>
            <?php else: ?>
                <span class="badge bg-success-subtle text-success border border-success-subtle">OPEN FOR MANUAL ENTRY</span>
            <?php endif; ?>
        </div>

        <form method="get" class="d-flex align-items-center gap-1 flex-nowrap">
            <a href="<?= e(url('pages/staff_sheet.php?date=' . urlencode($prevDayYmd))) ?>" class="btn btn-sm btn-outline-secondary flex-shrink-0" title="Previous Day"><i class="bi bi-chevron-left"></i></a>
            <div style="width:155px; flex:0 0 155px;">
                <input type="text" name="date" data-pk-date="1" value="<?= e(date('d/m/Y', strtotime($viewDate))) ?>" class="form-control form-control-sm">
            </div>
            <button type="submit" class="btn btn-sm btn-primary text-nowrap flex-shrink-0"><i class="bi bi-search me-1"></i>Load</button>
            <a href="<?= e(url('pages/staff_sheet.php?date=' . urlencode($nextDayYmd))) ?>" class="btn btn-sm btn-outline-secondary flex-shrink-0" title="Next Day"><i class="bi bi-chevron-right"></i></a>
            <?php if ($viewDate !== $todayStr): ?>
                <a href="<?= e(url('pages/staff_sheet.php')) ?>" class="btn btn-sm btn-outline-dark text-nowrap flex-shrink-0">Today</a>
            <?php endif; ?>
        </form>
    </div>
</div>

<?php if (is_admin() && $isSheetLocked): ?>
<form method="post" id="smUnlockForm" class="d-none">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="unlock_staff_sheet">
    <input type="hidden" name="sheet_date" value="<?= e($viewDate) ?>">
    <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
</form>
<?php endif; ?>

<!-- Printable Sheet Header -->
<div class="bbms-card p-2 px-3 mb-2 border-dark-subtle" id="smPrintHeader">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="d-flex align-items-center gap-2">
            <?php $logoUrl = bbms_logo_url(); if ($logoUrl !== ''): ?>
            <img src="<?= e($logoUrl) ?>" alt="Logo" style="height:40px;width:auto;object-fit:contain;">
            <?php endif; ?>
            <div>
                <h5 class="fw-bold mb-0"><?= e($centerTitle) ?> &mdash; Staff Manual Working Sheet</h5>
                <div class="small text-muted">
                    Date: <strong><?= e(format_date($viewDate)) ?></strong>
                    &bull; Opening Cash: <strong><?= format_money($totals['opening_cash']) ?></strong>
                    &bull; Opening Ready Stock: <strong><?= (int)$openSnap['total_ready'] ?></strong>
                </div>
            </div>
        </div>
        <div class="text-end small">
            <div class="fw-semibold">Prepared / Staff: <?= e(current_user()['full_name'] ?? current_user()['username'] ?? 'Staff') ?></div>
            <div class="text-muted"><?= $isSheetLocked ? 'LOCKED (' . e($sheet['locked_by'] ?? 'Staff') . ')' : 'Active Manual Sheet' ?></div>
        </div>
    </div>
</div>

<?php if (!$isReadOnly): ?>
<div class="d-flex flex-wrap gap-1 mb-1 bbms-no-print">
    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 fw-semibold" style="font-size:0.75rem;" data-bs-toggle="modal" data-bs-target="#smEditOpeningModal">
        <i class="bi bi-pencil me-1"></i>Edit Opening / Cash
    </button>
    <form method="post" class="d-inline" onsubmit="return confirm('Reset Opening Stock & Consumables from current live main software stock? (Your entries below stay unchanged)');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="sync_live_opening">
        <input type="hidden" name="sheet_date" value="<?= e($viewDate) ?>">
        <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
        <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-2 fw-semibold" style="font-size:0.75rem;" title="Read-only sync from main software current stock">
            <i class="bi bi-arrow-repeat me-1"></i>Sync Live Opening
        </button>
    </form>
    <?php if ($prevDayExists): ?>
    <form method="post" class="d-inline" onsubmit="return confirm('Use yesterday (<?= e(format_date($prevDayYmd)) ?>) Staff Sheet Closing Stock, Consumables & Cash as today Opening?');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="carry_prev_opening">
        <input type="hidden" name="sheet_date" value="<?= e($viewDate) ?>">
        <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
        <button type="submit" class="btn btn-sm btn-outline-success py-0 px-2 fw-semibold" style="font-size:0.75rem;">
            <i class="bi bi-skip-backward me-1"></i>Carry Yesterday Close
        </button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- Opening Stock & Opening Consumables Strip (Matches Shift Register Sheet) -->
<div id="smOpeningStrip" class="mb-2">
    <div class="bbms-card mb-1">
        <div class="bbms-card-header py-1 px-2 small fw-bold bg-light d-flex justify-content-between align-items-center">
            <span><i class="bi bi-box-arrow-in-right text-primary me-1"></i>Opening Stock (اوپننگ ریڈی اسٹاک)</span>
            <span class="badge bg-dark">Total Open: <?= (int)$openSnap['total_ready'] ?></span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-bordered text-center align-middle mb-0 small" data-no-sort="1">
                <tbody>
                    <tr class="fw-bold bg-light">
                        <?php foreach (get_blood_groups() as $bg): ?>
                        <td><div class="text-danger" style="font-size:0.7rem;"><?= e(format_blood_group($bg)) ?></div><div class="fs-6"><?= (int)($openSnap['groups'][$bg] ?? 0) ?></div></td>
                        <?php endforeach; ?>
                        <td><div class="text-info-emphasis" style="font-size:0.7rem;">FFP</div><div class="fs-6"><?= (int)($openSnap['ffp'] ?? 0) ?></div></td>
                        <td class="table-secondary"><div style="font-size:0.7rem;">TOTAL</div><div class="fs-6"><?= (int)$openSnap['total_ready'] ?></div></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
    <?php if (!empty($consChart)): ?>
    <div class="bbms-card">
        <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
            <span><i class="bi bi-box2-heart text-primary me-1"></i>Consumable Items (Open)</span>
        </div>
        <div class="d-flex flex-wrap text-center border-top">
            <?php foreach ($consChart as $cm):
                $cLbl = trim(str_ireplace(' Kit', '', (string)$cm['item_name']));
            ?>
            <div class="px-2 py-1 border-end border-bottom" style="flex:1 1 68px;">
                <div class="text-muted text-truncate" style="font-size:0.68rem;" title="<?= e($cm['item_name']) ?>"><?= e($cLbl) ?></div>
                <div class="fw-bold small"><?= (int)$cm['open'] ?></div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Manual Entry Form -->
<?php if (!$isReadOnly): ?>
<div class="bbms-card mb-2 bbms-no-print border-primary-subtle">
    <div class="bbms-card-header py-1 px-3 bg-primary-subtle text-primary-emphasis fw-bold small d-flex justify-content-between align-items-center">
        <span><i class="bi bi-plus-circle-fill me-1"></i>Add Manual Shift Entry (اسٹاف انٹری درج کریں &mdash; مین سافٹ ویئر پر کوئی اثر نہیں)</span>
        <span class="badge bg-primary">Next Slip #<?= e($nextSlipNo) ?></span>
    </div>
    <form method="post" class="p-2 px-3">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_staff_entry">
        <input type="hidden" name="sheet_date" value="<?= e($viewDate) ?>">
        <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
        <div class="row g-2 align-items-end">
            <div class="col-4 col-md-1">
                <label class="form-label small fw-semibold mb-0">Slip #</label>
                <input type="text" name="slip_no" value="<?= e($nextSlipNo) ?>" class="form-control form-control-sm fw-bold" required>
            </div>
            <div class="col-8 col-md-2">
                <label class="form-label small fw-semibold mb-0">Entry Type</label>
                <select name="entry_type" id="smEntryType" class="form-select form-select-sm fw-semibold" data-no-search="1">
                    <option value="OUT">OUT — Issue / Sale (-)</option>
                    <option value="IN">IN — In / Buy (+)</option>
                    <option value="BLEED">BLEED — Bleed (Cash In Only)</option>
                    <option value="DISC">DISC — Discard (-)</option>
                    <option value="DUE_REC">DUE REC — Recovery (+Cash)</option>
                    <option value="SEP">SEP — Separation Only</option>
                    <option value="CONS_IN">CONS+ — Consumable In</option>
                </select>
            </div>
            <div class="col-12 col-md-3">
                <label class="form-label small fw-semibold mb-0" id="smPartyLbl">Patient / Party / Source *</label>
                <input type="text" name="party_name" id="smPartyName" class="form-control form-control-sm" placeholder="Patient / Donor / Party name">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-0">Hospital / Ref</label>
                <input type="text" name="hospital_ref" class="form-control form-control-sm" placeholder="Hospital / Phone">
            </div>
            <div class="col-6 col-md-1 sm-stock-field">
                <label class="form-label small fw-semibold mb-0">Group</label>
                <select name="blood_group" id="smBg" class="form-select form-select-sm" data-no-search="1">
                    <option value="">--</option>
                    <?php foreach (get_blood_groups() as $bg): ?>
                    <option value="<?= e($bg) ?>"><?= e(format_blood_group($bg)) ?></option>
                    <?php endforeach; ?>
                    <option value="FFP">FFP</option>
                </select>
            </div>
            <div class="col-4 col-md-1 sm-stock-field">
                <label class="form-label small fw-semibold mb-0">Comp</label>
                <select name="component" id="smComp" class="form-select form-select-sm" data-no-search="1">
                    <option value="WB">WB</option>
                    <option value="PCV">PCV</option>
                    <option value="FFP">FFP</option>
                    <option value="PLT">PLT</option>
                    <option value="-">-</option>
                </select>
            </div>
            <div class="col-4 col-md-1 sm-stock-field">
                <label class="form-label small fw-semibold mb-0">Bag #</label>
                <input type="text" name="bag_no" class="form-control form-control-sm" placeholder="Bag #">
            </div>
            <div class="col-4 col-md-1 sm-stock-field">
                <label class="form-label small fw-semibold mb-0">Qty</label>
                <input type="number" name="qty" id="smQty" value="1" min="0" class="form-control form-control-sm text-center fw-bold">
            </div>
        </div>

        <div class="row g-2 align-items-end mt-1">
            <div class="col-6 col-md-2 sm-pay-field">
                <label class="form-label small fw-semibold mb-0">Payment Mode</label>
                <select name="payment_status" id="smPayStat" class="form-select form-select-sm fw-semibold" data-no-search="1">
                    <option value="Paid">Paid (Cash)</option>
                    <option value="Online">Online (Bank)</option>
                    <option value="Due">Due (Udhar)</option>
                    <option value="Partial">Partial</option>
                </select>
            </div>
            <div class="col-6 col-md-2 sm-pay-field" id="smBilledWrap">
                <label class="form-label small fw-semibold mb-0">Total Billed</label>
                <input type="number" step="0.01" min="0" name="billed_amount" id="smBilledAmt" class="form-control form-control-sm" placeholder="0">
            </div>
            <div class="col-6 col-md-2 sm-pay-field" id="smRecWrap">
                <label class="form-label small fw-semibold mb-0 text-success">Received</label>
                <input type="number" step="0.01" min="0" name="received_amount" id="smRecAmt" class="form-control form-control-sm fw-bold" placeholder="0">
            </div>
            <div class="col-6 col-md-2 sm-pay-field d-none" id="smDueWrap">
                <label class="form-label small fw-semibold mb-0 text-danger">Due (بقایا)</label>
                <input type="number" step="0.01" min="0" name="due_amount" id="smDueAmt" class="form-control form-control-sm fw-bold" placeholder="0">
            </div>
            <div class="col-6 col-md-2 d-none" id="smCashOutWrap">
                <label class="form-label small fw-semibold mb-0 text-danger">Cash Paid Out (Buy)</label>
                <input type="number" step="0.01" min="0" name="cash_out_amount" id="smCashOutAmt" class="form-control form-control-sm" placeholder="0">
            </div>
        </div>

        <?php if (!empty($consChart)): ?>
        <div class="mt-2">
            <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold d-inline-flex align-items-center gap-2" id="smToggleConsBtn" aria-expanded="false">
                <i class="bi bi-box2-heart text-primary"></i>
                <span>Consumable Items</span>
                <span class="badge bg-primary d-none" id="smConsCountBadge">0</span>
                <i class="bi bi-chevron-down small" id="smConsChevron"></i>
            </button>
            <div class="mt-2 p-2 rounded border bg-light-subtle d-flex align-items-center flex-wrap gap-2 d-none" id="smConsBox">
                <span class="small fw-bold text-muted w-100" id="smConsTitle"><i class="bi bi-box2-heart me-1"></i>Consumables Used (-):</span>
                <?php foreach ($consChart as $cm):
                    $cLbl = trim(str_ireplace(' Kit', '', (string)$cm['item_name']));
                ?>
                <div class="input-group input-group-sm" style="width:auto;">
                    <span class="input-group-text py-0 px-2 bg-light" style="font-size:0.73rem;"><?= e($cLbl) ?></span>
                    <input type="number" min="0" name="cons_qty[<?= (int)$cm['id'] ?>]" value="0" class="form-control form-control-sm text-center py-0 sm-cons-qty" style="width:46px;font-size:0.76rem;">
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="row g-2 align-items-end mt-1">
            <div class="col-12 col-md-8">
                <label class="form-label small fw-semibold mb-0">Notes</label>
                <input type="text" name="notes" class="form-control form-control-sm" placeholder="Optional notes / remarks...">
            </div>
            <div class="col-12 col-md-4 text-end">
                <button type="submit" class="btn btn-sm btn-primary fw-bold w-100"><i class="bi bi-check2-circle me-1"></i>Save Entry on Staff Sheet</button>
            </div>
        </div>
    </form>
</div>
<?php endif; ?>

<!-- Section 1: Chronological Register Entries -->
<div class="bbms-card mb-2" id="smSectionLog">
    <div class="bbms-card-header py-1 px-2 small fw-bold bg-light d-flex justify-content-between align-items-center">
        <span><i class="bi bi-list-ol text-primary me-1"></i>1. Chronological Staff Sheet Entries (ترتیب وار مکمل انٹریز &mdash; <?= count($entries) ?> Entries)</span>
        <span class="badge bg-dark"><?= count($entries) ?> Row(s)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered table-hover align-middle mb-0 small" id="smLogTable">
            <thead class="table-light">
                <tr>
                    <th style="width:46px;"># / Slip</th>
                    <th>Time</th>
                    <th>Type</th>
                    <th>Patient / Party / Source</th>
                    <th>Group / Comp / Bag #</th>
                    <th>Consumables Used</th>
                    <th class="text-end">Billed / Amt</th>
                    <th class="text-end">Paid / In</th>
                    <th class="text-end">Due</th>
                    <th>Staff</th>
                    <?php if (!$isReadOnly): ?><th class="text-end bbms-no-print" style="width:125px;">Action</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($entries)): ?>
                <tr><td colspan="<?= $isReadOnly ? 10 : 11 ?>" class="text-center text-muted py-3">No manual entries recorded for this date yet. Use the form above to enter staff shift activity.</td></tr>
                <?php else: foreach ($entries as $idx => $r):
                    [$tCls, $tLbl] = $typeBadge((string)$r['entry_type']);
                    $hasDue = (float)$r['due_amount'] > 0.009;
                    $grpDisp = trim(($r['blood_group'] !== '' ? format_blood_group((string)$r['blood_group']) : '') . ($r['component'] !== '' && $r['component'] !== '-' ? ' ' . $r['component'] : ''));
                    if ((int)$r['qty'] > 0) {
                        $grpDisp .= ' x' . (int)$r['qty'];
                    }
                    if (!empty($r['bag_no'])) {
                        $grpDisp .= ' [' . $r['bag_no'] . ']';
                    }
                ?>
                <tr>
                    <td class="text-nowrap fw-semibold"><?= $idx + 1 ?> <small class="text-muted">(<code>#<?= e($r['slip_no']) ?></code>)</small></td>
                    <td class="text-nowrap"><?= e(date('h:i A', strtotime((string)$r['entry_datetime']))) ?></td>
                    <td><span class="badge <?= e($tCls) ?>"><?= e($tLbl) ?></span></td>
                    <td>
                        <div class="fw-semibold"><?= e($r['party_name']) ?></div>
                        <?php if (!empty($r['hospital_ref'])): ?><div class="text-muted" style="font-size:0.72rem;"><?= e($r['hospital_ref']) ?></div><?php endif; ?>
                        <?php if (!empty($r['notes'])): ?><div class="text-muted fst-italic" style="font-size:0.71rem;"><?= e($r['notes']) ?></div><?php endif; ?>
                    </td>
                    <td><?= $grpDisp !== '' ? e($grpDisp) : '<span class="text-muted">—</span>' ?></td>
                    <td class="text-muted"><?= !empty($r['consumables_text']) ? e($r['consumables_text']) : '—' ?></td>
                    <td class="text-end fw-semibold">
                        <?php if ((float)$r['cash_out_amount'] > 0): ?>
                            <span class="text-danger">-<?= format_money($r['cash_out_amount']) ?> (Out)</span>
                        <?php elseif ((float)$r['billed_amount'] > 0): ?>
                            <?= format_money($r['billed_amount']) ?>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                    <td class="text-end fw-semibold <?= ($r['payment_status'] === 'Online') ? 'text-info-emphasis' : 'text-success' ?>">
                        <?php if ((float)$r['received_amount'] > 0): ?>
                            <?= format_money($r['received_amount']) ?>
                            <?= ($r['payment_status'] === 'Online') ? '<small class="d-block" style="font-size:0.68rem;">Online</small>' : '' ?>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                    <td class="text-end <?= $hasDue ? 'text-danger fw-bold' : 'text-muted' ?>"><?= $hasDue ? format_money($r['due_amount']) : '—' ?></td>
                    <td class="text-muted"><?= e($r['staff_name']) ?></td>
                    <?php if (!$isReadOnly): ?>
                    <td class="text-end bbms-no-print text-nowrap">
                        <?php if ($hasDue): ?>
                        <button type="button" class="btn btn-sm btn-primary py-0 px-1 sm-btn-collect"
                                data-id="<?= (int)$r['id'] ?>"
                                data-slip="<?= e($r['slip_no']) ?>"
                                data-party="<?= e($r['party_name']) ?>"
                                data-date="<?= e($r['sheet_date']) ?>"
                                data-date-disp="<?= e(format_date($r['sheet_date'])) ?>"
                                data-due="<?= e(number_format((float)$r['due_amount'], 2, '.', '')) ?>"
                                title="Collect Remaining Due"><i class="bi bi-cash-coin"></i></button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1 sm-btn-edit"
                                data-id="<?= (int)$r['id'] ?>"
                                data-slip="<?= e($r['slip_no']) ?>"
                                data-type="<?= e($r['entry_type']) ?>"
                                data-party="<?= e($r['party_name']) ?>"
                                data-hosp="<?= e($r['hospital_ref']) ?>"
                                data-bg="<?= e($r['blood_group']) ?>"
                                data-comp="<?= e($r['component']) ?>"
                                data-bag="<?= e($r['bag_no']) ?>"
                                data-qty="<?= (int)$r['qty'] ?>"
                                data-constxt="<?= e($r['consumables_text']) ?>"
                                data-status="<?= e($r['payment_status']) ?>"
                                data-billed="<?= e(number_format((float)$r['billed_amount'], 2, '.', '')) ?>"
                                data-rec="<?= e(number_format((float)$r['received_amount'], 2, '.', '')) ?>"
                                data-due="<?= e(number_format((float)$r['due_amount'], 2, '.', '')) ?>"
                                data-cashout="<?= e(number_format((float)$r['cash_out_amount'], 2, '.', '')) ?>"
                                data-notes="<?= e($r['notes']) ?>"
                                title="Edit Entry"><i class="bi bi-pencil"></i></button>
                        <button type="button" class="btn btn-sm btn-outline-danger py-0 px-1 sm-btn-delete"
                                data-action="void_staff_entry"
                                data-id-name="entry_id"
                                data-id-val="<?= (int)$r['id'] ?>"
                                data-summary="Slip #<?= e($r['slip_no']) ?> — <?= e($r['party_name']) ?> (<?= e($r['entry_type']) ?>)"
                                title="Delete Entry"><i class="bi bi-trash"></i></button>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Closing Ready Stock & Closing Consumable Items Strip -->
<div id="smClosingStockStrip" class="mb-2">
    <div class="bbms-card border-success-subtle mb-1">
        <div class="bbms-card-header py-1 px-2 small fw-bold bg-light d-flex justify-content-between align-items-center">
            <span><i class="bi bi-box-arrow-left text-success me-1"></i>Closing Ready Stock Balance (اختتامی ریڈی اسٹاک)</span>
            <span class="badge bg-success">Total Ready: <?= (int)$closeSnap['total_ready'] ?></span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-bordered text-center align-middle mb-0 small" data-no-sort="1">
                <tbody>
                    <tr class="fw-bold bg-light">
                        <?php foreach (get_blood_groups() as $bg): ?>
                        <td><div class="text-danger" style="font-size:0.7rem;"><?= e(format_blood_group($bg)) ?></div><div class="fs-6"><?= (int)($closeSnap['groups'][$bg] ?? 0) ?></div></td>
                        <?php endforeach; ?>
                        <td><div class="text-info-emphasis" style="font-size:0.7rem;">FFP</div><div class="fs-6"><?= (int)($closeSnap['ffp'] ?? 0) ?></div></td>
                        <td class="table-success"><div class="text-success-emphasis" style="font-size:0.7rem;">TOTAL</div><div class="fs-6"><?= (int)$closeSnap['total_ready'] ?></div></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
    <?php if (!empty($consChart)): ?>
    <div class="bbms-card border-success-subtle">
        <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
            <span><i class="bi bi-box2-heart text-success me-1"></i>Consumable Items (Close)</span>
        </div>
        <div class="d-flex flex-wrap text-center border-top">
            <?php foreach ($consChart as $cm):
                $cLbl = trim(str_ireplace(' Kit', '', (string)$cm['item_name']));
            ?>
            <div class="px-2 py-1 border-end border-bottom" style="flex:1 1 68px;">
                <div class="text-muted text-truncate" style="font-size:0.68rem;" title="<?= e($cm['item_name']) ?>"><?= e($cLbl) ?></div>
                <div class="fw-bold small"><?= (int)$cm['close'] ?></div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Section 2 & 3: Staff Expense & Cash / Online / Due Reconciliation -->
<div class="row g-2 mb-2" id="smSectionFinance">
    <div class="col-md-6">
        <div class="bbms-card h-100">
            <div class="bbms-card-header py-1 px-2 small fw-bold bg-light d-flex justify-content-between align-items-center">
                <span><i class="bi bi-wallet2 text-danger me-1"></i>2. Staff Sheet Expenses (اسٹاف خرچہ)</span>
                <span class="badge bg-danger">Total: <?= format_money($totals['expense_total']) ?></span>
            </div>
            <?php if (!$isReadOnly): ?>
            <form method="post" class="p-2 border-bottom row g-1 align-items-end bbms-no-print">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_staff_expense">
                <input type="hidden" name="expense_date" value="<?= e($viewDate) ?>">
                <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                <div class="col-5">
                    <input type="text" name="exp_description" class="form-control form-control-sm" placeholder="Expense description (e.g. Tea, Ice, Courier)" required>
                </div>
                <div class="col-3">
                    <input type="number" step="0.01" min="0.01" name="exp_amount" class="form-control form-control-sm" placeholder="Amount" required>
                </div>
                <div class="col-2">
                    <select name="exp_payment_status" class="form-select form-select-sm" data-no-search="1">
                        <option value="Paid">Cash</option>
                        <option value="Online">Online</option>
                        <option value="Due">Due</option>
                    </select>
                </div>
                <div class="col-2">
                    <button type="submit" class="btn btn-sm btn-danger w-100 fw-semibold">+ Add</button>
                </div>
            </form>
            <?php endif; ?>
            <div class="table-responsive">
                <table class="table table-sm table-bordered align-middle mb-0 small" id="smExpenseTable">
                    <thead class="table-light">
                        <tr>
                            <th>Description</th>
                            <th class="text-center">Mode</th>
                            <th class="text-end">Amount</th>
                            <?php if (!$isReadOnly): ?><th class="text-end bbms-no-print" style="width:90px;">Action</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($expenses)): ?>
                        <tr><td colspan="<?= $isReadOnly ? 3 : 4 ?>" class="text-center text-muted py-2">No expenses on this sheet.</td></tr>
                        <?php else: foreach ($expenses as $ex):
                            $exStat = (string)$ex['payment_status'];
                        ?>
                        <tr>
                            <td><?= e($ex['description']) ?></td>
                            <td class="text-center">
                                <?php if ($exStat === 'Due'): ?><span class="badge bg-warning-subtle text-dark border">Due</span>
                                <?php elseif ($exStat === 'Online'): ?><span class="badge bg-info-subtle text-info-emphasis border">Online</span>
                                <?php elseif ($exStat === 'Settled'): ?><span class="badge bg-secondary-subtle text-dark border">Settled Later</span>
                                <?php else: ?><span class="badge bg-success-subtle text-success">Paid</span><?php endif; ?>
                            </td>
                            <td class="text-end fw-bold"><?= format_money($ex['amount']) ?></td>
                            <?php if (!$isReadOnly): ?>
                            <td class="text-end bbms-no-print text-nowrap">
                                <?php if ($exStat === 'Due'): ?>
                                <button type="button" class="btn btn-sm btn-primary py-0 px-1 sm-btn-pay-exp"
                                        data-id="<?= (int)$ex['id'] ?>"
                                        data-desc="<?= e($ex['description']) ?>"
                                        data-amt="<?= e(format_money($ex['amount'])) ?>"
                                        data-date="<?= e($ex['expense_date']) ?>"
                                        title="Pay Due Expense"><i class="bi bi-check2"></i></button>
                                <?php endif; ?>
                                <?php if ($exStat !== 'Settled'): ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1 sm-btn-edit-exp"
                                        data-id="<?= (int)$ex['id'] ?>"
                                        data-desc="<?= e($ex['description']) ?>"
                                        data-amount="<?= e(number_format((float)$ex['amount'], 2, '.', '')) ?>"
                                        data-status="<?= e($exStat) ?>"
                                        title="Edit Expense"><i class="bi bi-pencil"></i></button>
                                <?php endif; ?>
                                <button type="button" class="btn btn-sm btn-outline-danger py-0 px-1 sm-btn-delete"
                                        data-action="void_staff_expense"
                                        data-id-name="expense_id"
                                        data-id-val="<?= (int)$ex['id'] ?>"
                                        data-summary="Expense: <?= e($ex['description']) ?> (<?= e(format_money($ex['amount'])) ?>)"
                                        title="Delete Expense"><i class="bi bi-trash"></i></button>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-md-6">
        <div class="bbms-card h-100">
            <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
                <span><i class="bi bi-cash-stack text-success me-1"></i>3. Cash, Online (Bank) &amp; Due Reconciliation (کیش، بینک اور بقایا کا خلاصہ)</span>
            </div>
            <div class="p-2">
                <table class="table table-sm table-bordered mb-0 small" id="smFinanceTable">
                    <tr>
                        <td class="text-muted">Opening Cash Float (اوپننگ کیش)</td>
                        <td class="text-end fw-semibold">+ <?= format_money($totals['opening_cash']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Total Sales / Billed Amount (کل بلنگ)</td>
                        <td class="text-end fw-bold"><?= format_money($totals['sales_billed']) ?></td>
                    </tr>
                    <?php if ((float)$totals['due_received'] > 0): ?>
                    <tr>
                        <td class="text-muted">Due Received (پچھلا بقایا وصول)</td>
                        <td class="text-end fw-bold text-success">+ <?= format_money($totals['due_received']) ?></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <td class="text-muted">Cash Received (نقد وصولی)</td>
                        <td class="text-end fw-bold text-success">+ <?= format_money($totals['cash_in']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Cash Out &amp; Cash Expenses (نقد خرچہ / خریداری)</td>
                        <td class="text-end text-danger">- <?= format_money($totals['total_cash_out']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Receivable Due (لینے ہیں)</td>
                        <td class="text-end fw-bold text-primary"><?= format_money($totals['receivable_due']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Payable / Expense Due (دینے ہیں)</td>
                        <td class="text-end fw-bold text-danger"><?= format_money($totals['expense_due']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Online / Bank In (آن لائن وصولی)</td>
                        <td class="text-end fw-bold text-info-emphasis">+ <?= format_money($totals['online_in']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Online Expenses (آن لائن خرچہ)</td>
                        <td class="text-end text-danger">- <?= format_money($totals['expense_online']) ?></td>
                    </tr>
                    <tr class="table-info fw-bold">
                        <td>Net Online / Bank Balance (بینک بیلنس)</td>
                        <td class="text-end fs-6 text-info-emphasis"><?= format_money($totals['net_online']) ?></td>
                    </tr>
                    <tr class="table-success fw-bold border-top border-2">
                        <td>Final Cash in Hand (بقایا نقد کیش)</td>
                        <td class="text-end fs-6 text-dark"><?= format_money($totals['final_cash']) ?></td>
                    </tr>
                    <?php
                    $smRecByDisp = trim((string)($sheet['received_by_name'] ?? ''));
                    $smRecAmtDisp = ($sheet['received_amount'] !== null && $sheet['received_amount'] !== '') ? (float)$sheet['received_amount'] : null;
                    ?>
                    <?php if ($isSheetLocked && ($smRecByDisp !== '' || $smRecAmtDisp !== null)): ?>
                    <tr class="table-warning fw-bold">
                        <td>Amount Received By (وصول کنندہ): <span class="text-dark"><?= e($smRecByDisp !== '' ? $smRecByDisp : '—') ?></span></td>
                        <td class="text-end fs-6 text-dark"><?= $smRecAmtDisp !== null ? format_money($smRecAmtDisp) : '—' ?></td>
                    </tr>
                    <?php endif; ?>
                </table>

                <div class="mt-2 pt-2 border-top bbms-no-print">
                    <?php if ($isSheetLocked): ?>
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <div class="small text-success fw-semibold">
                                <i class="bi bi-lock-fill me-1"></i>Sheet LOCKED by <strong><?= e($sheet['locked_by'] ?? 'Staff') ?></strong>
                                <span class="text-muted fw-normal">(<?= e(format_datetime($sheet['locked_at'] ?? '')) ?>)</span>
                            </div>
                            <?php if (is_admin()): ?>
                            <button type="button" class="btn btn-sm btn-outline-warning text-dark fw-semibold" onclick="if(confirm('Unlock Staff Sheet for <?= e(format_date($viewDate)) ?>?')) document.getElementById('smUnlockForm').submit();">
                                <i class="bi bi-unlock me-1"></i>Unlock Sheet (Admin)
                            </button>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <form method="post" class="p-2 rounded border border-warning bg-warning-subtle bg-opacity-50" onsubmit="return confirm('Lock Staff Sheet for <?= e(format_date($viewDate)) ?>?\n\nFinal Cash in Hand: <?= e(format_money($totals['final_cash'])) ?>\nNet Online / Bank: <?= e(format_money($totals['net_online'])) ?>\n\nAfter locking, staff cannot edit or delete entries on this sheet.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="lock_staff_sheet">
                            <input type="hidden" name="sheet_date" value="<?= e($viewDate) ?>">
                            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                            <div class="row g-2 align-items-end">
                                <div class="col-sm-5">
                                    <label class="form-label small fw-bold mb-1 text-dark">Amount Received By (نام)</label>
                                    <input type="text" name="received_by_name" class="form-control form-control-sm" value="<?= e($smRecByDisp) ?>" placeholder="e.g. Qaiser Sb / Owner">
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label small fw-bold mb-1 text-dark">Received Amount (PKR)</label>
                                    <input type="number" step="0.01" min="0" name="received_amount" class="form-control form-control-sm fw-bold" value="<?= e(number_format($smRecAmtDisp !== null ? $smRecAmtDisp : (float)$totals['final_cash'], 2, '.', '')) ?>" placeholder="Amount">
                                </div>
                                <div class="col-sm-3">
                                    <button type="submit" class="btn btn-sm btn-danger w-100 fw-semibold text-nowrap">
                                        <i class="bi bi-lock-fill me-1"></i>Lock Sheet (شیٹ لاک کریں)
                                    </button>
                                </div>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Section 4: Collapsible Stock & Consumable Charts (Hidden by default behind button) -->
<div class="mb-2 bbms-no-print">
    <button type="button" class="btn btn-sm btn-outline-dark fw-semibold w-100 d-flex justify-content-between align-items-center py-2 px-3" id="smToggleChartsBtn" aria-expanded="false">
        <span><i class="bi bi-bar-chart-steps text-danger me-2"></i>Stock Chart &amp; Consumable Chart (Open / In / Out / Close)</span>
        <span class="d-flex align-items-center gap-2">
            <span class="badge bg-dark">Open: <?= (int)$openSnap['total_ready'] ?> &bull; Ready: <?= (int)$closeSnap['total_ready'] ?></span>
            <i class="bi bi-chevron-down" id="smChartsChevron"></i>
        </span>
    </button>
</div>
<div class="row g-2 mb-2 d-none bbms-no-print" id="smSectionStock">
    <div class="col-md-7">
        <div class="bbms-card h-100">
            <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
                <span><i class="bi bi-droplet-half text-danger me-1"></i>4. Stock Chart (Opening &rarr; In / Out / Discard &rarr; Closing Ready)</span>
                <span class="badge bg-dark">Open: <?= (int)$openSnap['total_ready'] ?> &bull; Ready: <?= (int)$closeSnap['total_ready'] ?></span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered text-center align-middle mb-0 small" id="smStockTable" data-no-sort="1">
                    <thead class="table-light">
                        <tr>
                            <th>Status</th>
                            <?php foreach (get_blood_groups() as $bg): ?><th class="text-danger"><?= e(format_blood_group($bg)) ?></th><?php endforeach; ?>
                            <th class="text-info-emphasis">FFP</th>
                            <th>Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td class="fw-semibold text-start">Opening</td>
                            <?php foreach (get_blood_groups() as $bg): ?><td><?= (int)($openSnap['groups'][$bg] ?? 0) ?></td><?php endforeach; ?>
                            <td><?= (int)($openSnap['ffp'] ?? 0) ?></td>
                            <td class="fw-bold"><?= (int)$openSnap['total_ready'] ?></td>
                        </tr>
                        <tr class="text-primary">
                            <td class="fw-semibold text-start">In (+)</td>
                            <?php foreach (get_blood_groups() as $bg): $iv = (int)($gm[$bg]['in'] ?? 0); ?><td><?= $iv > 0 ? '+' . $iv : '0' ?></td><?php endforeach; ?>
                            <?php $ffpIn = (int)($gm['FFP']['in'] ?? 0); ?>
                            <td><?= $ffpIn > 0 ? '+' . $ffpIn : '0' ?></td>
                            <td class="fw-bold"><?= (int)$totals['bags_in'] > 0 ? '+' . (int)$totals['bags_in'] : '0' ?></td>
                        </tr>
                        <tr class="text-danger">
                            <td class="fw-semibold text-start">Out (-)</td>
                            <?php foreach (get_blood_groups() as $bg): $ov = (int)($gm[$bg]['out'] ?? 0); ?><td><?= $ov > 0 ? '-' . $ov : '0' ?></td><?php endforeach; ?>
                            <?php $ffpOut = (int)($gm['FFP']['out'] ?? 0); ?>
                            <td><?= $ffpOut > 0 ? '-' . $ffpOut : '0' ?></td>
                            <td class="fw-bold"><?= (int)$totals['bags_out'] > 0 ? '-' . (int)$totals['bags_out'] : '0' ?></td>
                        </tr>
                        <?php if ((int)$totals['bags_discarded'] > 0): ?>
                        <tr class="text-secondary">
                            <td class="fw-semibold text-start">Discard (-)</td>
                            <?php foreach (get_blood_groups() as $bg): $dv = (int)($gm[$bg]['discard'] ?? 0); ?><td><?= $dv > 0 ? '-' . $dv : '0' ?></td><?php endforeach; ?>
                            <?php $ffpD = (int)($gm['FFP']['discard'] ?? 0); ?>
                            <td><?= $ffpD > 0 ? '-' . $ffpD : '0' ?></td>
                            <td class="fw-bold">-<?= (int)$totals['bags_discarded'] ?></td>
                        </tr>
                        <?php endif; ?>
                        <tr class="table-success fw-bold">
                            <td class="text-start">Ready / Close</td>
                            <?php foreach (get_blood_groups() as $bg): ?><td><?= (int)($closeSnap['groups'][$bg] ?? 0) ?></td><?php endforeach; ?>
                            <td><?= (int)($closeSnap['ffp'] ?? 0) ?></td>
                            <td><?= (int)$closeSnap['total_ready'] ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-md-5">
        <div class="bbms-card h-100">
            <div class="bbms-card-header py-1 px-2 small fw-bold bg-light">
                <span><i class="bi bi-box2-heart text-primary me-1"></i>Consumable Chart (Open &rarr; In / Used &rarr; Closing)</span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered align-middle mb-0 small" id="smConsTable" data-no-sort="1">
                    <thead class="table-light"><tr><th>Item</th><th class="text-center">Open</th><th class="text-center">In (+)</th><th class="text-center">Used (-)</th><th class="text-end">Ready</th></tr></thead>
                    <tbody>
                        <?php if (empty($consChart)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-2">No consumable items found.</td></tr>
                        <?php else: foreach ($consChart as $cm): ?>
                        <tr>
                            <td class="fw-semibold"><?= e($cm['item_name']) ?></td>
                            <td class="text-center fw-semibold"><?= (int)$cm['open'] ?></td>
                            <td class="text-center text-primary"><?= (int)$cm['in'] > 0 ? '+' . (int)$cm['in'] : '0' ?></td>
                            <td class="text-center text-danger"><?= (int)$cm['used'] > 0 ? '-' . (int)$cm['used'] : '0' ?></td>
                            <td class="text-end fw-bold"><?= (int)$cm['close'] ?> <?= e($cm['unit_label']) ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Export / Share / Print Bar -->
<div class="mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2 bbms-no-print">
    <a href="<?= e(url('pages/staff_history.php')) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-clock-history me-1"></i>Staff Sheet History</a>
    <div class="d-flex gap-2 flex-wrap">
        <?php $smExportSel = '#smPrintHeader, #smOpeningStrip, #smSectionLog, #smClosingStockStrip, #smSectionFinance, #smPrintSigs'; ?>
        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold"
                data-doc-download="1"
                data-doc-selector="<?= e($smExportSel) ?>"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Staff_Manual_Sheet_' . $sheetFileSafe . '.pdf') ?>"
                data-doc-title="<?= e('Staff Manual Sheet - ' . format_date($viewDate)) ?>">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </button>
        <a href="<?= e($waHref) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success fw-semibold"
                data-doc-whatsapp="1"
                data-wa-url="<?= e($waHref) ?>"
                data-doc-selector="<?= e($smExportSel) ?>"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Staff_Manual_Sheet_' . $sheetFileSafe . '.pdf') ?>"
                data-share-title="<?= e('Staff Manual Sheet - ' . format_date($viewDate)) ?>"
                data-share-text="<?= e($waMsg) ?>">
            <i class="bi bi-whatsapp me-1"></i>WhatsApp PDF
        </a>
        <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold"
                data-doc-share="1"
                data-doc-selector="<?= e($smExportSel) ?>"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Staff_Manual_Sheet_' . $sheetFileSafe . '.pdf') ?>"
                data-share-title="<?= e('Staff Manual Sheet - ' . format_date($viewDate)) ?>"
                data-share-text="<?= e($waMsg) ?>">
            <i class="bi bi-share me-1"></i>Share PDF
        </button>
        <button type="button" onclick="window.print()" class="btn btn-sm btn-dark fw-semibold">
            <i class="bi bi-printer me-1"></i>Print Staff Sheet
        </button>
    </div>
</div>

<div class="d-none d-print-flex justify-content-between mt-3 pt-2 small" id="smPrintSigs">
    <div class="text-center" style="width:220px;border-top:1px solid #000;padding-top:4px;">Staff Signature</div>
    <div class="text-center" style="width:220px;border-top:1px solid #000;padding-top:4px;">Checked By</div>
</div>

<?php if (false && !$isSheetLocked): ?>
<!-- Lock Sheet Modal -->
<div class="modal fade bbms-no-print" id="smLockModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="lock_staff_sheet">
            <input type="hidden" name="sheet_date" value="<?= e($viewDate) ?>">
            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
            <div class="modal-header py-2 bg-dark text-white">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-lock-fill me-1"></i>Lock Staff Sheet (<?= e(format_date($viewDate)) ?>)</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <p class="mb-2">Locking this Staff Sheet freezes entries for <strong><?= e(format_date($viewDate)) ?></strong> (Final Cash in Hand: <strong><?= format_money($totals['final_cash']) ?></strong>).</p>
                <div class="text-muted">Only Admin can unlock a locked sheet later.</div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-dark fw-semibold">Confirm Lock Sheet</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if (!$isReadOnly): ?>
<!-- Edit Opening Cash / Stock Modal -->
<div class="modal fade bbms-no-print" id="smEditOpeningModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_opening_manual">
            <input type="hidden" name="sheet_date" value="<?= e($viewDate) ?>">
            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
            <div class="modal-header py-2 bg-primary text-white">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-pencil-square me-1"></i>Edit Opening Cash &amp; Stock (<?= e(format_date($viewDate)) ?>)</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="row g-2 mb-3">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold mb-1">Opening Cash Float (PKR)</label>
                        <input type="number" step="0.01" min="0" name="opening_cash" value="<?= e(number_format((float)$totals['opening_cash'], 2, '.', '')) ?>" class="form-control form-control-sm fw-bold">
                    </div>
                </div>
                <div class="fw-bold mb-1">Opening Blood Stock (Groups &amp; FFP)</div>
                <div class="row g-2 mb-3">
                    <?php foreach (get_blood_groups() as $bg): ?>
                    <div class="col-3 col-md-2">
                        <label class="form-label text-danger fw-bold mb-0" style="font-size:0.75rem;"><?= e(format_blood_group($bg)) ?></label>
                        <input type="number" min="0" name="open_bg[<?= e($bg) ?>]" value="<?= (int)($openSnap['groups'][$bg] ?? 0) ?>" class="form-control form-control-sm text-center fw-bold">
                    </div>
                    <?php endforeach; ?>
                    <div class="col-3 col-md-2">
                        <label class="form-label text-info-emphasis fw-bold mb-0" style="font-size:0.75rem;">FFP</label>
                        <input type="number" min="0" name="open_ffp" value="<?= (int)($openSnap['ffp'] ?? 0) ?>" class="form-control form-control-sm text-center fw-bold">
                    </div>
                </div>
                <?php if (!empty($consChart)): ?>
                <div class="fw-bold mb-1">Opening Consumables</div>
                <div class="row g-2">
                    <?php foreach ($consChart as $cm): ?>
                    <div class="col-6 col-md-4">
                        <label class="form-label mb-0 text-muted" style="font-size:0.75rem;"><?= e($cm['item_name']) ?></label>
                        <input type="number" min="0" name="open_cons[<?= (int)$cm['id'] ?>]" value="<?= (int)$cm['open'] ?>" class="form-control form-control-sm text-center fw-bold">
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary fw-semibold">Save Opening Values</button>
            </div>
        </form>
    </div>
</div>

<!-- Collect Due Modal -->
<div class="modal fade bbms-no-print" id="smCollectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="collect_staff_due">
            <input type="hidden" name="entry_id" id="smCdId" value="">
            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
            <div class="modal-header py-2 bg-primary text-white">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-cash-coin me-1"></i>Collect Staff Sheet Due (بقایا وصول کریں)</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="alert alert-light border py-2 mb-2">
                    Slip #<strong id="smCdSlip"></strong> &bull; <strong id="smCdParty"></strong> (<span id="smCdOrigDate"></span>)
                </div>
                <div class="row g-2">
                    <div class="col-4">
                        <label class="form-label fw-semibold mb-1">Amount *</label>
                        <input type="number" step="0.01" min="0.01" name="collect_amount" id="smCdAmount" class="form-control form-control-sm fw-bold" required>
                    </div>
                    <div class="col-4">
                        <label class="form-label fw-semibold mb-1">Mode</label>
                        <select name="collect_mode" class="form-select form-select-sm" data-no-search="1">
                            <option value="Paid">Cash</option>
                            <option value="Online">Online (Bank)</option>
                        </select>
                    </div>
                    <div class="col-4">
                        <label class="form-label fw-semibold mb-1">Date</label>
                        <input type="text" name="collect_date" data-pk-date="1" value="<?= e(date('d/m/Y', strtotime($todayStr))) ?>" class="form-control form-control-sm" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary fw-semibold">Confirm Collect</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Entry Modal -->
<div class="modal fade bbms-no-print" id="smEditEntryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="edit_staff_entry">
            <input type="hidden" name="entry_id" id="smEeId" value="">
            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
            <div class="modal-header py-2 bg-dark text-white">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-pencil-square me-1"></i>Edit Staff Sheet Entry</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="row g-2">
                    <div class="col-3">
                        <label class="form-label fw-semibold mb-1">Slip #</label>
                        <input type="text" name="slip_no" id="smEeSlip" class="form-control form-control-sm" required>
                    </div>
                    <div class="col-3">
                        <label class="form-label fw-semibold mb-1">Type</label>
                        <select name="entry_type" id="smEeType" class="form-select form-select-sm" data-no-search="1">
                            <option value="OUT">OUT</option>
                            <option value="IN">IN / Buy</option>
                            <option value="BLEED">BLEED</option>
                            <option value="DISC">DISC</option>
                            <option value="DUE_REC">DUE_REC</option>
                            <option value="SEP">SEP (Only)</option>
                            <option value="CONS_IN">CONS_IN</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold mb-1">Patient / Party / Source *</label>
                        <input type="text" name="party_name" id="smEeParty" class="form-control form-control-sm" required>
                    </div>
                    <div class="col-4">
                        <label class="form-label fw-semibold mb-1">Hospital / Ref</label>
                        <input type="text" name="hospital_ref" id="smEeHosp" class="form-control form-control-sm">
                    </div>
                    <div class="col-2">
                        <label class="form-label fw-semibold mb-1">Group</label>
                        <select name="blood_group" id="smEeBg" class="form-select form-select-sm" data-no-search="1">
                            <option value="">--</option>
                            <?php foreach (get_blood_groups() as $bg): ?>
                            <option value="<?= e($bg) ?>"><?= e(format_blood_group($bg)) ?></option>
                            <?php endforeach; ?>
                            <option value="FFP">FFP</option>
                        </select>
                    </div>
                    <div class="col-2">
                        <label class="form-label fw-semibold mb-1">Comp</label>
                        <select name="component" id="smEeComp" class="form-select form-select-sm" data-no-search="1">
                            <option value="WB">WB</option>
                            <option value="PCV">PCV</option>
                            <option value="FFP">FFP</option>
                            <option value="PLT">PLT</option>
                            <option value="-">-</option>
                        </select>
                    </div>
                    <div class="col-2">
                        <label class="form-label fw-semibold mb-1">Bag #</label>
                        <input type="text" name="bag_no" id="smEeBag" class="form-control form-control-sm">
                    </div>
                    <div class="col-2">
                        <label class="form-label fw-semibold mb-1">Qty</label>
                        <input type="number" min="0" name="qty" id="smEeQty" class="form-control form-control-sm">
                    </div>
                    <div class="col-3">
                        <label class="form-label fw-semibold mb-1">Payment Status</label>
                        <select name="payment_status" id="smEePayStat" class="form-select form-select-sm" data-no-search="1">
                            <option value="Paid">Paid</option>
                            <option value="Online">Online</option>
                            <option value="Due">Due</option>
                            <option value="Partial">Partial</option>
                        </select>
                    </div>
                    <div class="col-3">
                        <label class="form-label fw-semibold mb-1">Billed</label>
                        <input type="number" step="0.01" min="0" name="billed_amount" id="smEeBilled" class="form-control form-control-sm">
                    </div>
                    <div class="col-3">
                        <label class="form-label fw-semibold mb-1">Received</label>
                        <input type="number" step="0.01" min="0" name="received_amount" id="smEeRec" class="form-control form-control-sm">
                    </div>
                    <div class="col-3">
                        <label class="form-label fw-semibold mb-1">Due</label>
                        <input type="number" step="0.01" min="0" name="due_amount" id="smEeDue" class="form-control form-control-sm">
                    </div>
                    <div class="col-3">
                        <label class="form-label fw-semibold mb-1">Cash Out (Buy)</label>
                        <input type="number" step="0.01" min="0" name="cash_out_amount" id="smEeCashOut" class="form-control form-control-sm">
                    </div>
                    <div class="col-4">
                        <label class="form-label fw-semibold mb-1">Consumables Text</label>
                        <input type="text" name="consumables_text" id="smEeConsTxt" class="form-control form-control-sm">
                    </div>
                    <div class="col-5">
                        <label class="form-label fw-semibold mb-1">Notes</label>
                        <input type="text" name="notes" id="smEeNotes" class="form-control form-control-sm">
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-dark fw-semibold">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Expense Modal -->
<div class="modal fade bbms-no-print" id="smEditExpModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="edit_staff_expense">
            <input type="hidden" name="expense_id" id="smExId" value="">
            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
            <div class="modal-header py-2 bg-dark text-white">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-pencil me-1"></i>Edit Staff Expense</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small row g-2">
                <div class="col-12">
                    <label class="form-label fw-semibold mb-1">Description</label>
                    <input type="text" name="exp_description" id="smExDesc" class="form-control form-control-sm" required>
                </div>
                <div class="col-6">
                    <label class="form-label fw-semibold mb-1">Amount</label>
                    <input type="number" step="0.01" min="0.01" name="exp_amount" id="smExAmt" class="form-control form-control-sm" required>
                </div>
                <div class="col-6">
                    <label class="form-label fw-semibold mb-1">Payment Mode</label>
                    <select name="exp_payment_status" id="smExStat" class="form-select form-select-sm" data-no-search="1">
                        <option value="Paid">Cash</option>
                        <option value="Online">Online</option>
                        <option value="Due">Due</option>
                    </select>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-dark fw-semibold">Update Expense</button>
            </div>
        </form>
    </div>
</div>

<!-- Pay Due Expense Modal -->
<div class="modal fade bbms-no-print" id="smPayExpModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="pay_staff_expense_due">
            <input type="hidden" name="expense_id" id="smPeId" value="">
            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
            <div class="modal-header py-2 bg-primary text-white">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-check2-circle me-1"></i>Pay Due Expense</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="alert alert-light border py-2 mb-2" id="smPeDesc"></div>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label fw-semibold mb-1">Mode</label>
                        <select name="payout_mode" class="form-select form-select-sm" data-no-search="1">
                            <option value="Paid">Cash</option>
                            <option value="Online">Online</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold mb-1">Date</label>
                        <input type="text" name="payout_date" data-pk-date="1" value="<?= e(date('d/m/Y', strtotime($todayStr))) ?>" class="form-control form-control-sm" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary fw-semibold">Confirm Payment</button>
            </div>
        </form>
    </div>
</div>

<!-- Safe Checkbox-Gated Delete Modal -->
<div class="modal fade bbms-no-print" id="smConfirmDeleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content border-danger">
            <?= csrf_field() ?>
            <input type="hidden" name="action" id="smDelAction" value="">
            <input type="hidden" name="" id="smDelIdInput" value="">
            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
            <div class="modal-header py-2 bg-danger text-white">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-exclamation-triangle-fill me-1"></i>Confirm Safe Delete (حذف کرنے کی تصدیق)</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="alert alert-danger py-2 mb-3" id="smDelSummary"></div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="smDelChk">
                    <label class="form-check-label fw-semibold" for="smDelChk">Yes, I want to delete this record (ہاں، میں یہ ریکارڈ حذف کرنا چاہتا ہوں)</label>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-danger fw-semibold" id="smDelSubmit" disabled><i class="bi bi-trash me-1"></i>Delete Record</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const typeSel = document.getElementById("smEntryType");
    const partyLbl = document.getElementById("smPartyLbl");
    const partyIn = document.getElementById("smPartyName");
    const paySel = document.getElementById("smPayStat");
    const billedWrap = document.getElementById("smBilledWrap");
    const recWrap = document.getElementById("smRecWrap");
    const dueWrap = document.getElementById("smDueWrap");
    const cashOutWrap = document.getElementById("smCashOutWrap");
    const billedIn = document.getElementById("smBilledAmt");
    const recIn = document.getElementById("smRecAmt");
    const dueIn = document.getElementById("smDueAmt");
    const consTitle = document.getElementById("smConsTitle");
    const consToggleBtn = document.getElementById("smToggleConsBtn");
    const consBox = document.getElementById("smConsBox");
    const consChevron = document.getElementById("smConsChevron");
    const consCountBadge = document.getElementById("smConsCountBadge");
    const consInputs = document.querySelectorAll(".sm-cons-qty");
    const stockFields = document.querySelectorAll(".sm-stock-field");
    const payFields = document.querySelectorAll(".sm-pay-field");

    function setConsOpen(open) {
        if (!consBox) return;
        consBox.classList.toggle("d-none", !open);
        if (consToggleBtn) consToggleBtn.setAttribute("aria-expanded", open ? "true" : "false");
        if (consChevron) {
            consChevron.classList.toggle("bi-chevron-up", open);
            consChevron.classList.toggle("bi-chevron-down", !open);
        }
    }
    function refreshConsBadge() {
        let tot = 0;
        consInputs.forEach(function(inp){ tot += Math.max(0, parseInt(inp.value || "0", 10) || 0); });
        if (consCountBadge) {
            consCountBadge.textContent = tot + " selected";
            consCountBadge.classList.toggle("d-none", tot <= 0);
        }
    }
    if (consToggleBtn && consBox) {
        consToggleBtn.addEventListener("click", function(){
            setConsOpen(consBox.classList.contains("d-none"));
        });
    }
    consInputs.forEach(function(inp){ inp.addEventListener("input", refreshConsBadge); });

    function syncForm() {
        const et = typeSel ? typeSel.value : "OUT";
        const ps = paySel ? paySel.value : "Paid";
        if (partyLbl) {
            partyLbl.textContent = et === "IN" ? "Supplier / Source *" : (et === "BLEED" ? "Patient / Donor Name *" : (et === "DUE_REC" ? "Party / Patient Name *" : "Patient / Party / Source *"));
        }
        if (consTitle) {
            consTitle.innerHTML = et === "CONS_IN"
                ? "<i class=\"bi bi-box2-heart text-primary me-1\"></i><strong>Consumables In (+):</strong>"
                : "<i class=\"bi bi-box2-heart me-1\"></i>Consumables Used (-):";
        }
        if (et === "CONS_IN") {
            setConsOpen(true);
        }
        const hideStock = (et === "DUE_REC" || et === "CONS_IN" || et === "BLEED" || et === "SEP");
        stockFields.forEach(function(el){ el.classList.toggle("d-none", hideStock); });
        const isDisc = (et === "DISC");
        payFields.forEach(function(el){ el.classList.toggle("d-none", isDisc); });
        if (cashOutWrap) cashOutWrap.classList.toggle("d-none", !(et === "IN" || et === "CONS_IN"));

        if (!isDisc && paySel) {
            if (et === "DUE_REC") {
                if (billedWrap) billedWrap.classList.add("d-none");
                if (recWrap) recWrap.classList.remove("d-none");
                if (dueWrap) dueWrap.classList.add("d-none");
            } else if (ps === "Paid" || ps === "Online") {
                if (billedWrap) billedWrap.classList.add("d-none");
                if (recWrap) recWrap.classList.remove("d-none");
                if (dueWrap) dueWrap.classList.add("d-none");
            } else if (ps === "Due") {
                if (billedWrap) billedWrap.classList.add("d-none");
                if (recWrap) recWrap.classList.add("d-none");
                if (dueWrap) dueWrap.classList.remove("d-none");
            } else {
                if (billedWrap) billedWrap.classList.remove("d-none");
                if (recWrap) recWrap.classList.remove("d-none");
                if (dueWrap) dueWrap.classList.remove("d-none");
            }
        }
        if (partyIn) {
            partyIn.required = !(et === "DISC" || et === "SEP" || et === "CONS_IN");
        }
    }
    if (typeSel) typeSel.addEventListener("change", syncForm);
    if (paySel) paySel.addEventListener("change", syncForm);
    if (billedIn && recIn && dueIn) {
        billedIn.addEventListener("input", function(){
            if (paySel && paySel.value === "Partial") {
                const t = parseFloat(billedIn.value) || 0;
                const r = parseFloat(recIn.value) || 0;
                dueIn.value = Math.max(0, t - r).toFixed(2).replace(/\.00$/, "");
            }
        });
        recIn.addEventListener("input", function(){
            if (paySel && paySel.value === "Partial") {
                const t = parseFloat(billedIn.value) || 0;
                const r = parseFloat(recIn.value) || 0;
                if (t > 0) dueIn.value = Math.max(0, t - r).toFixed(2).replace(/\.00$/, "");
            }
        });
    }
    syncForm();

    // Collect Due Modal
    const colEl = document.getElementById("smCollectModal");
    if (colEl && window.bootstrap) {
        const colModal = new bootstrap.Modal(colEl);
        document.querySelectorAll(".sm-btn-collect").forEach(function(btn){
            btn.addEventListener("click", function(){
                document.getElementById("smCdId").value = btn.getAttribute("data-id") || "";
                document.getElementById("smCdSlip").textContent = btn.getAttribute("data-slip") || "";
                document.getElementById("smCdParty").textContent = btn.getAttribute("data-party") || "";
                document.getElementById("smCdOrigDate").textContent = btn.getAttribute("data-date-disp") || "";
                document.getElementById("smCdAmount").value = btn.getAttribute("data-due") || "0";
                colModal.show();
            });
        });
    }

    // Edit Entry Modal
    const eeEl = document.getElementById("smEditEntryModal");
    if (eeEl && window.bootstrap) {
        const eeModal = new bootstrap.Modal(eeEl);
        document.querySelectorAll(".sm-btn-edit").forEach(function(btn){
            btn.addEventListener("click", function(){
                document.getElementById("smEeId").value = btn.getAttribute("data-id") || "";
                document.getElementById("smEeSlip").value = btn.getAttribute("data-slip") || "";
                document.getElementById("smEeType").value = btn.getAttribute("data-type") || "OUT";
                document.getElementById("smEeParty").value = btn.getAttribute("data-party") || "";
                document.getElementById("smEeHosp").value = btn.getAttribute("data-hosp") || "";
                document.getElementById("smEeBg").value = btn.getAttribute("data-bg") || "";
                document.getElementById("smEeComp").value = btn.getAttribute("data-comp") || "WB";
                document.getElementById("smEeBag").value = btn.getAttribute("data-bag") || "";
                document.getElementById("smEeQty").value = btn.getAttribute("data-qty") || "1";
                document.getElementById("smEeConsTxt").value = btn.getAttribute("data-constxt") || "";
                document.getElementById("smEePayStat").value = btn.getAttribute("data-status") || "Paid";
                document.getElementById("smEeBilled").value = btn.getAttribute("data-billed") || "0.00";
                document.getElementById("smEeRec").value = btn.getAttribute("data-rec") || "0.00";
                document.getElementById("smEeDue").value = btn.getAttribute("data-due") || "0.00";
                document.getElementById("smEeCashOut").value = btn.getAttribute("data-cashout") || "0.00";
                document.getElementById("smEeNotes").value = btn.getAttribute("data-notes") || "";
                eeModal.show();
            });
        });
    }

    // Edit Expense Modal
    const exEl = document.getElementById("smEditExpModal");
    if (exEl && window.bootstrap) {
        const exModal = new bootstrap.Modal(exEl);
        document.querySelectorAll(".sm-btn-edit-exp").forEach(function(btn){
            btn.addEventListener("click", function(){
                document.getElementById("smExId").value = btn.getAttribute("data-id") || "";
                document.getElementById("smExDesc").value = btn.getAttribute("data-desc") || "";
                document.getElementById("smExAmt").value = btn.getAttribute("data-amount") || "0";
                document.getElementById("smExStat").value = btn.getAttribute("data-status") || "Paid";
                exModal.show();
            });
        });
    }

    // Pay Due Expense Modal
    const peEl = document.getElementById("smPayExpModal");
    if (peEl && window.bootstrap) {
        const peModal = new bootstrap.Modal(peEl);
        document.querySelectorAll(".sm-btn-pay-exp").forEach(function(btn){
            btn.addEventListener("click", function(){
                document.getElementById("smPeId").value = btn.getAttribute("data-id") || "";
                document.getElementById("smPeDesc").textContent = (btn.getAttribute("data-desc") || "") + " (" + (btn.getAttribute("data-amt") || "") + ")";
                peModal.show();
            });
        });
    }

    // Collapsible Stock & Consumable Charts
    const chartsBtn = document.getElementById("smToggleChartsBtn");
    const chartsSec = document.getElementById("smSectionStock");
    const chartsChev = document.getElementById("smChartsChevron");
    if (chartsBtn && chartsSec) {
        chartsBtn.addEventListener("click", function(){
            const isHidden = chartsSec.classList.contains("d-none");
            chartsSec.classList.toggle("d-none", !isHidden);
            chartsBtn.setAttribute("aria-expanded", isHidden ? "true" : "false");
            if (chartsChev) {
                chartsChev.classList.toggle("bi-chevron-up", isHidden);
                chartsChev.classList.toggle("bi-chevron-down", !isHidden);
            }
        });
    }

    // Safe Delete Modal
    const delEl = document.getElementById("smConfirmDeleteModal");
    if (delEl && window.bootstrap) {
        const delModal = new bootstrap.Modal(delEl);
        const chk = document.getElementById("smDelChk");
        const sub = document.getElementById("smDelSubmit");
        chk.addEventListener("change", function(){ sub.disabled = !chk.checked; });
        document.querySelectorAll(".sm-btn-delete").forEach(function(btn){
            btn.addEventListener("click", function(){
                document.getElementById("smDelAction").value = btn.getAttribute("data-action") || "";
                const idIn = document.getElementById("smDelIdInput");
                idIn.name = btn.getAttribute("data-id-name") || "entry_id";
                idIn.value = btn.getAttribute("data-id-val") || "";
                document.getElementById("smDelSummary").textContent = btn.getAttribute("data-summary") || "";
                chk.checked = false;
                sub.disabled = true;
                delModal.show();
            });
        });
    }
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
