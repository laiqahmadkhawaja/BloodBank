<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('laboratory.view');

bbms_simple_defaults_ensure();
bbms_daily_report_ensure();
bbms_lab_register_ensure();
bbms_consumables_ensure();

$uid = (int)current_user()['id'];
$todayStr = date('Y-m-d');
$openShift = bbms_get_open_shift();

$hasExplicitDate = !empty($_GET['date']);
$viewDate = bbms_parse_date((string)($_GET['date'] ?? ''), $todayStr) ?: $todayStr;
$scopeParam = (string)($_GET['scope'] ?? '');
$shiftIdParam = (int)($_GET['shift_id'] ?? 0);

$selectedShift = null;
if ($shiftIdParam > 0) {
    $selectedShift = db_fetch_one("SELECT * FROM daily_shift_handovers WHERE id = ?", [$shiftIdParam], 'i') ?: null;
} elseif ($scopeParam === '' && !$hasExplicitDate && $openShift !== null) {
    $selectedShift = $openShift;
}

$labLocksRaw = setting('lab_locked_dates_json', []);
$labLockedDates = is_array($labLocksRaw) ? $labLocksRaw : (json_decode((string)$labLocksRaw, true) ?: []);
$labLockInfo = $labLockedDates[$viewDate] ?? null;
$isLabDateLocked = is_array($labLockInfo);

$useShiftScope = ($selectedShift !== null && $scopeParam !== 'day');
$isShiftClosed = ($useShiftScope && ($selectedShift['status'] ?? '') === 'Closed');
$adminUnlocked = (($isShiftClosed || $isLabDateLocked) && is_admin() && (($_GET['admin_unlock'] ?? '') === '1'));
$isClosedShiftReadOnly = (($isShiftClosed || $isLabDateLocked) && !$adminUnlocked);
$sinceDt = $useShiftScope ? (string)$selectedShift['started_at'] : null;
$untilDt = ($useShiftScope && !empty($selectedShift['ended_at'])) ? (string)$selectedShift['ended_at'] : null;
$scopeShiftId = $useShiftScope ? (int)$selectedShift['id'] : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $retDate = trim((string)($_POST['ret_date'] ?? $viewDate));
    $retScope = trim((string)($_POST['ret_scope'] ?? ($useShiftScope ? 'shift' : 'day')));
    $retShiftId = (int)($_POST['ret_shift_id'] ?? ($scopeShiftId ?? 0));
    $retTo = trim((string)($_POST['ret_to'] ?? ''));
    $backUrl = ($retTo === 'due_list')
        ? 'pages/lab_history.php?view=due'
        : ('pages/lab_register.php?date=' . urlencode($retDate) . '&scope=' . urlencode($retScope) . ($retShiftId > 0 ? '&shift_id=' . $retShiftId : ''));

    try {
        $mutatingActions = ['add_lab_entry', 'edit_lab_entry', 'void_lab_entry', 'add_lab_expense', 'edit_lab_expense', 'void_lab_expense', 'deduct_lab_consumables', 'reverse_lab_consumable'];
        if (in_array($action, $mutatingActions, true) && !is_admin()) {
            $chkDate = bbms_parse_date((string)($_POST['entry_date'] ?? $_POST['expense_date'] ?? $retDate), $retDate) ?: $retDate;
            if (!empty($labLockedDates[$chkDate])) {
                throw new RuntimeException('Lab Sheet for ' . format_date($chkDate) . ' is LOCKED. Contact Admin to unlock.');
            }
        }
        if ($action === 'lock_lab_sheet') {
            $lockDate = bbms_parse_date((string)($_POST['lock_date'] ?? $retDate), $retDate) ?: $retDate;
            $lockSum = bbms_lab_get_summary($lockDate, null, null, null);
            $ltLock = $lockSum['totals'] ?? [];
            $labLockedDates[$lockDate] = [
                'locked_by' => (string)(current_user()['full_name'] ?? 'Staff'),
                'locked_by_id' => $uid,
                'locked_at' => date('Y-m-d H:i:s'),
                'entry_count' => (int)($ltLock['entry_count'] ?? 0),
                'cash_received' => round((float)($ltLock['cash_received'] ?? 0), 2),
                'expense_total' => round((float)($ltLock['expense_total'] ?? 0), 2),
                'final_cash' => round((float)($ltLock['final_amount'] ?? 0), 2),
                'online_net' => round((float)($ltLock['online_net'] ?? 0), 2),
            ];
            $lockJson = json_encode($labLockedDates, JSON_UNESCAPED_UNICODE);
            $lkExists = db_fetch_val("SELECT id FROM system_settings WHERE setting_key = 'lab_locked_dates_json' LIMIT 1");
            if ($lkExists) {
                db_exec("UPDATE system_settings SET setting_value = ?, value_type = 'json', is_deleted = 0 WHERE setting_key = 'lab_locked_dates_json'", [$lockJson], 's');
            } else {
                db_exec(
                    "INSERT INTO system_settings (setting_group, setting_key, setting_value, value_type, label, description)
                     VALUES ('laboratory', 'lab_locked_dates_json', ?, 'json', 'Locked Lab Sheets', 'Per-date locked Lab register sheets')",
                    [$lockJson]
                );
            }
            load_settings(true);
            audit_log('LAB_SHEET_LOCKED', 'laboratory', null, $lockDate, null, $labLockedDates[$lockDate]);
            set_flash('success', 'Lab Sheet for ' . format_date($lockDate) . ' is now LOCKED (Final Cash in Hand: ' . format_money($ltLock['final_amount'] ?? 0) . ').');
            redirect('pages/lab_register.php?scope=day&date=' . urlencode($lockDate));
        } elseif ($action === 'unlock_lab_sheet') {
            if (!is_admin()) {
                throw new RuntimeException('Only Admin can unlock a locked Lab Sheet.');
            }
            $unlockDate = bbms_parse_date((string)($_POST['lock_date'] ?? $retDate), $retDate) ?: $retDate;
            unset($labLockedDates[$unlockDate]);
            $lockJson = json_encode($labLockedDates, JSON_UNESCAPED_UNICODE);
            db_exec("UPDATE system_settings SET setting_value = ?, value_type = 'json', is_deleted = 0 WHERE setting_key = 'lab_locked_dates_json'", [$lockJson], 's');
            load_settings(true);
            audit_log('LAB_SHEET_UNLOCKED', 'laboratory', null, $unlockDate, null, ['unlocked_by' => current_user()['full_name'] ?? 'Admin']);
            set_flash('info', 'Lab Sheet for ' . format_date($unlockDate) . ' has been unlocked by Admin.');
            redirect('pages/lab_register.php?scope=day&date=' . urlencode($unlockDate));
        } elseif ($action === 'start_lab_shift') {
            $opName = (string)(current_user()['full_name'] ?? 'Lab Operator');
            $openAmt = max(0.0, (float)($_POST['opening_cash'] ?? 0));
            $newShiftId = bbms_start_daily_shift($uid, $opName, $openAmt, 'Started from Lab Register', '');
            set_flash('success', 'Your Lab shift has started. Opening Cash: ' . format_money($openAmt));
            redirect('pages/lab_register.php?scope=shift&shift_id=' . $newShiftId);
        } elseif ($action === 'close_lab_shift') {
            $sid = (int)($_POST['shift_id'] ?? 0);
            $handoverTo = trim((string)($_POST['handover_to'] ?? ''));
            $notes = trim((string)($_POST['handover_notes'] ?? ''));
            if ($handoverTo === '') {
                throw new RuntimeException('Please select who you are handing over cash & shift to (e.g. Samar / Doctor Sahib).');
            }
            $closed = bbms_close_daily_shift($sid, $uid, $handoverTo, $notes);
            logout_user();
            session_start();
            set_flash(
                'success',
                "Lab Shift {$closed['shift_code']} closed & handed over to {$handoverTo} (Closing Cash: " . format_money($closed['closing_cash']) . "). You have been signed out."
            );
            redirect('login.php');
        } elseif ($action === 'add_lab_entry') {
            if ($retShiftId > 0) {
                bbms_assert_shift_mutable($retShiftId);
            }
            $slipNo = trim((string)($_POST['slip_no'] ?? ''));
            $ptName = trim((string)($_POST['patient_name'] ?? ''));
            $ptAge = trim((string)($_POST['patient_age'] ?? ''));
            $ptSex = trim((string)($_POST['patient_sex'] ?? ''));
            $ageSexLegacy = trim((string)($_POST['age_sex'] ?? ''));
            if ($ageSexLegacy !== '' && $ptAge === '' && $ptSex === '') {
                $ageSex = $ageSexLegacy;
            } else {
                $ageDisplay = ($ptAge !== '' && is_numeric($ptAge)) ? ($ptAge . ' Y') : $ptAge;
                $sexShort = match (strtolower($ptSex)) {
                    'male', 'm' => 'M',
                    'female', 'f' => 'F',
                    'other' => 'Other',
                    default => $ptSex,
                };
                if ($ageDisplay !== '' && $sexShort !== '') {
                    $ageSex = $ageDisplay . ' ' . $sexShort;
                } elseif ($ageDisplay !== '') {
                    $ageSex = $ageDisplay;
                } else {
                    $ageSex = $sexShort;
                }
            }
            $testProc = trim((string)($_POST['test_procedure'] ?? ''));
            $refBy = trim((string)($_POST['ref_by'] ?? ''));
            $drName = trim((string)($_POST['dr_name'] ?? ''));
            $payStatRaw = (string)($_POST['payment_status'] ?? 'Paid');
            $payStat = in_array($payStatRaw, ['Paid', 'Due', 'Partial', 'Online'], true) ? $payStatRaw : 'Paid';
            $receivedAmt = max(0.0, round((float)($_POST['received_amount'] ?? 0), 2));
            $dueAmt = max(0.0, round((float)($_POST['due_amount'] ?? 0), 2));
            $postedTotalFee = max(0.0, round((float)($_POST['total_fee'] ?? 0), 2));
            $shareAmt = max(0.0, round((float)($_POST['share_amount'] ?? 0), 2));
            $drShareAmt = max(0.0, round((float)($_POST['dr_share_amount'] ?? 0), 2));
            $entryDate = bbms_parse_date($retDate, $todayStr) ?: $todayStr;

            if ($ptName === '' || $testProc === '') {
                throw new RuntimeException('Patient Name and Test / Procedure are required.');
            }
            if ($payStat === 'Paid' || $payStat === 'Online') {
                $dueAmt = 0.0;
            } elseif ($payStat === 'Due') {
                $receivedAmt = 0.0;
                if ($dueAmt <= 0 && $postedTotalFee > 0) {
                    $dueAmt = $postedTotalFee;
                }
                if ($dueAmt <= 0) {
                    throw new RuntimeException('Please enter Due Amount (لینے ہیں) when Payment Status is Due.');
                }
            } else {
                if ($dueAmt <= 0 && $postedTotalFee > $receivedAmt) {
                    $dueAmt = round($postedTotalFee - $receivedAmt, 2);
                }
                if ($dueAmt <= 0 && $receivedAmt <= 0) {
                    throw new RuntimeException('Please enter Total Fee / Received / Due amount.');
                }
                if ($dueAmt <= 0) {
                    $payStat = 'Paid';
                } elseif ($receivedAmt <= 0) {
                    $payStat = 'Due';
                }
            }
            $totalFee = round($receivedAmt + $dueAmt, 2);
            if ($slipNo === '') {
                $maxRow = db_fetch_one("SELECT MAX(CAST(slip_no AS UNSIGNED)) AS mx FROM lab_test_entries WHERE is_deleted = 0 AND entry_date = ?", [$entryDate], 's');
                $slipNo = (string)(((int)($maxRow['mx'] ?? 0)) + 1);
            }

            $linkShiftId = ($entryDate === $todayStr && $openShift) ? (int)$openShift['id'] : null;
            $entryDt = ($entryDate === $todayStr) ? date('Y-m-d H:i:s') : ($entryDate . ' ' . date('H:i:s'));
            $id = db_insert(
                "INSERT INTO lab_test_entries
                    (entry_date, entry_datetime, shift_id, slip_no, patient_name, age_sex, test_procedure, ref_by, dr_name, payment_status, total_fee, received_amount, due_amount, share_amount, dr_share_amount, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$entryDate, $entryDt, $linkShiftId, $slipNo, $ptName, $ageSex, $testProc, $refBy, $drName, $payStat, $totalFee, $receivedAmt, $dueAmt, $shareAmt, $drShareAmt, $uid]
            );
            audit_log('LAB_ENTRY_ADDED', 'laboratory', $id, $slipNo, null, ['patient' => $ptName, 'test' => $testProc, 'received' => $receivedAmt, 'due' => $dueAmt, 'ref_share' => $shareAmt, 'dr_share' => $drShareAmt]);
            set_flash('success', "Lab entry Slip #{$slipNo} ({$ptName} — {$testProc}) added.");
        } elseif ($action === 'collect_lab_due') {
            $eid = (int)($_POST['entry_id'] ?? 0);
            $row = db_fetch_one("SELECT * FROM lab_test_entries WHERE id = ? AND is_deleted = 0", [$eid], 'i');
            if (!$row) {
                throw new RuntimeException('Lab entry not found.');
            }
            $remDue = round((float)$row['due_amount'], 2);
            if ($remDue <= 0.009) {
                throw new RuntimeException('No due remaining on this slip.');
            }
            $reqAmt = isset($_POST['collect_amount']) && $_POST['collect_amount'] !== ''
                ? round((float)$_POST['collect_amount'], 2)
                : $remDue;
            $collect = min($remDue, max(0.0, $reqAmt));
            if ($collect <= 0.009) {
                throw new RuntimeException('Please enter a valid collection amount greater than 0.');
            }
            $collectModeRaw = (string)($_POST['collect_mode'] ?? 'Paid');
            $collectMode = in_array($collectModeRaw, ['Paid', 'Online'], true) ? $collectModeRaw : 'Paid';
            $collectDate = bbms_parse_date((string)($_POST['collect_date'] ?? ''), $todayStr) ?: $todayStr;
            $newDue = round(max(0.0, $remDue - $collect), 2);
            $sameDayShift = ($row['entry_date'] === $collectDate)
                && (!$openShift || (int)($row['shift_id'] ?? 0) === (int)$openShift['id'])
                && ($collectMode === 'Paid' || $row['payment_status'] === 'Online' || (float)$row['received_amount'] == 0.0);

            db_begin();
            try {
                if ($sameDayShift) {
                    $newRec = round((float)$row['received_amount'] + $collect, 2);
                    $newStat = ($newDue <= 0.009) ? $collectMode : 'Partial';
                    db_exec(
                        "UPDATE lab_test_entries SET received_amount = ?, due_amount = ?, payment_status = ? WHERE id = ?",
                        [$newRec, $newDue, $newStat, $eid],
                        'ddsi'
                    );
                } else {
                    // Past date or closed shift: keep original sheet's Cash Received locked; credit collection on $collectDate / active shift!
                    $newStat = ($newDue <= 0.009) ? 'Paid' : 'Partial';
                    $notePart = "Due " . format_money($collect) . " collected on " . format_date($collectDate) . " (" . ($collectMode === 'Online' ? 'Online' : 'Cash') . ")";
                    $mergedNotes = trim((string)($row['notes'] ?? ''));
                    $mergedNotes = mb_substr($mergedNotes !== '' ? ($mergedNotes . ' | ' . $notePart) : $notePart, 0, 250);
                    db_exec(
                        "UPDATE lab_test_entries SET due_amount = ?, payment_status = ?, notes = ? WHERE id = ?",
                        [$newDue, $newStat, $mergedNotes, $eid],
                        'dssi'
                    );
                    $recShiftId = ($collectDate === $todayStr && $openShift) ? (int)$openShift['id'] : null;
                    $recDt = ($collectDate === $todayStr) ? date('Y-m-d H:i:s') : ($collectDate . ' ' . date('H:i:s'));
                    $recSlip = 'DUE-' . $row['slip_no'];
                    $recProc = mb_substr('Due Recovery (' . format_date($row['entry_date']) . ' Slip #' . $row['slip_no'] . ': ' . $row['test_procedure'] . ')', 0, 195);
                    $recNote = 'Recovered from entry #' . $eid;
                    db_insert(
                        "INSERT INTO lab_test_entries
                            (entry_date, entry_datetime, shift_id, slip_no, patient_name, age_sex, test_procedure, ref_by, dr_name, payment_status, total_fee, received_amount, due_amount, share_amount, dr_share_amount, notes, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?, 0.00, 0.00, 0.00, ?, ?)",
                        [$collectDate, $recDt, $recShiftId, $recSlip, $row['patient_name'], $row['age_sex'], $recProc, $row['ref_by'], $row['dr_name'], $collectMode, $collect, $recNote, $uid]
                    );
                }
                db_commit();
            } catch (Throwable $ex) {
                db_rollback();
                throw $ex;
            }
            audit_log('LAB_DUE_COLLECTED', 'laboratory', $eid, (string)$row['slip_no'], null, [
                'collected' => $collect,
                'mode' => $collectMode,
                'collect_date' => $collectDate,
                'same_window' => $sameDayShift,
            ]);
            set_flash(
                'success',
                "Collected " . format_money($collect) . " ({$collectMode}) for Slip #{$row['slip_no']} ({$row['patient_name']}) "
                . ($sameDayShift ? 'on this sheet.' : ('added to ' . format_date($collectDate) . ' cash/sheet (original sheet cash preserved).'))
            );
        } elseif ($action === 'edit_lab_entry') {
            $eid = (int)($_POST['entry_id'] ?? 0);
            $old = db_fetch_one("SELECT * FROM lab_test_entries WHERE id = ? AND is_deleted = 0", [$eid], 'i');
            if (!$old) {
                throw new RuntimeException('Lab entry not found.');
            }
            bbms_assert_shift_mutable(!empty($old['shift_id']) ? (int)$old['shift_id'] : null, (string)$old['entry_datetime']);
            $slipNo = trim((string)($_POST['slip_no'] ?? $old['slip_no']));
            $ptName = trim((string)($_POST['patient_name'] ?? ''));
            $ageSex = trim((string)($_POST['age_sex'] ?? ''));
            $testProc = trim((string)($_POST['test_procedure'] ?? ''));
            $refBy = trim((string)($_POST['ref_by'] ?? ''));
            $drName = trim((string)($_POST['dr_name'] ?? ''));
            $payStatRaw = (string)($_POST['payment_status'] ?? $old['payment_status']);
            $payStat = in_array($payStatRaw, ['Paid', 'Due', 'Partial', 'Online'], true) ? $payStatRaw : 'Paid';
            $recAmt = max(0.0, round((float)($_POST['received_amount'] ?? 0), 2));
            $dueAmt = max(0.0, round((float)($_POST['due_amount'] ?? 0), 2));
            $postedTot = max(0.0, round((float)($_POST['total_fee'] ?? 0), 2));
            $shareAmt = max(0.0, round((float)($_POST['share_amount'] ?? 0), 2));
            $drShareAmt = max(0.0, round((float)($_POST['dr_share_amount'] ?? 0), 2));
            $sharePaid = in_array((int)($_POST['share_paid'] ?? 0), [0, 1, 2], true) && $shareAmt > 0 ? (int)$_POST['share_paid'] : 0;
            $drSharePaid = in_array((int)($_POST['dr_share_paid'] ?? 0), [0, 1, 2], true) && $drShareAmt > 0 ? (int)$_POST['dr_share_paid'] : 0;
            $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 250);

            if ($ptName === '' || $testProc === '') {
                throw new RuntimeException('Patient Name and Test / Procedure are required.');
            }
            if ($payStat === 'Paid' || $payStat === 'Online') {
                $dueAmt = 0.0;
            } elseif ($payStat === 'Due') {
                $recAmt = 0.0;
                if ($dueAmt <= 0 && $postedTot > 0) {
                    $dueAmt = $postedTot;
                }
            } else {
                if ($dueAmt <= 0 && $postedTot > $recAmt) {
                    $dueAmt = round($postedTot - $recAmt, 2);
                }
            }
            $isRecoveryRow = str_starts_with((string)$old['slip_no'], 'DUE-') && (float)$old['total_fee'] == 0.0;
            $totalFee = $isRecoveryRow ? $postedTot : round($recAmt + $dueAmt, 2);

            db_exec(
                "UPDATE lab_test_entries
                 SET slip_no = ?, patient_name = ?, age_sex = ?, test_procedure = ?, ref_by = ?, dr_name = ?,
                     payment_status = ?, total_fee = ?, received_amount = ?, due_amount = ?,
                     share_amount = ?, share_paid = ?, dr_share_amount = ?, dr_share_paid = ?, notes = ?
                 WHERE id = ?",
                [$slipNo, $ptName, $ageSex, $testProc, $refBy, $drName, $payStat, $totalFee, $recAmt, $dueAmt, $shareAmt, $sharePaid, $drShareAmt, $drSharePaid, $notes, $eid],
                'sssssssddddidisi'
            );
            audit_log('LAB_ENTRY_EDITED', 'laboratory', $eid, $slipNo, json_encode($old), [
                'patient' => $ptName, 'status' => $payStat, 'received' => $recAmt, 'due' => $dueAmt,
            ]);
            set_flash('success', "Updated Lab entry Slip #{$slipNo} ({$ptName}).");
        } elseif ($action === 'mark_share_paid' || $action === 'mark_dr_share_paid') {
            $isDr = ($action === 'mark_dr_share_paid');
            $eid = (int)($_POST['entry_id'] ?? 0);
            $row = db_fetch_one("SELECT * FROM lab_test_entries WHERE id = ? AND is_deleted = 0", [$eid], 'i');
            if (!$row) {
                throw new RuntimeException('Lab entry not found.');
            }
            $amtCol = $isDr ? 'dr_share_amount' : 'share_amount';
            $flagCol = $isDr ? 'dr_share_paid' : 'share_paid';
            $shareLabel = $isDr ? 'Doctor Share' : 'Ref By Share';
            $partyName = trim((string)($row[$isDr ? 'dr_name' : 'ref_by'] ?? '')) ?: ($isDr ? 'Doctor' : 'Referral');
            $shareVal = round((float)($row[$amtCol] ?? 0), 2);
            if ($shareVal <= 0.009) {
                throw new RuntimeException("No {$shareLabel} amount set on Slip #{$row['slip_no']}.");
            }
            if ((int)($row[$flagCol] ?? 0) !== 0) {
                throw new RuntimeException("{$shareLabel} is already marked paid/settled for Slip #{$row['slip_no']}.");
            }
            $payModeRaw = (string)($_POST['pay_mode'] ?? 'Paid');
            $payMode = in_array($payModeRaw, ['Paid', 'Online'], true) ? $payModeRaw : 'Paid';
            $payDate = bbms_parse_date((string)($_POST['pay_date'] ?? ''), $todayStr) ?: $todayStr;
            $sameDayShift = ($row['entry_date'] === $payDate)
                && ($payDate !== $todayStr || !$openShift || (int)($row['shift_id'] ?? 0) === (int)$openShift['id'])
                && ($payMode === 'Paid');

            db_begin();
            try {
                if ($sameDayShift) {
                    db_exec("UPDATE lab_test_entries SET {$flagCol} = 1 WHERE id = ?", [$eid], 'i');
                } else {
                    // Past date / closed shift / Online: keep original date's closing cash untouched and log payout on $payDate.
                    $notePart = "{$shareLabel} " . format_money($shareVal) . " paid on " . format_date($payDate) . " (" . ($payMode === 'Online' ? 'Online' : 'Cash') . ")";
                    $mergedNotes = trim((string)($row['notes'] ?? ''));
                    $mergedNotes = mb_substr($mergedNotes !== '' ? ($mergedNotes . ' | ' . $notePart) : $notePart, 0, 250);
                    db_exec("UPDATE lab_test_entries SET {$flagCol} = 2, notes = ? WHERE id = ?", [$mergedNotes, $eid], 'si');
                    $expShiftId = ($payDate === $todayStr && $openShift) ? (int)$openShift['id'] : null;
                    $expDt = ($payDate === $todayStr) ? date('Y-m-d H:i:s') : ($payDate . ' ' . date('H:i:s'));
                    $expDesc = mb_substr("{$shareLabel} Payout — {$partyName} (Slip #{$row['slip_no']} " . format_date($row['entry_date']) . " | {$row['patient_name']})", 0, 240);
                    db_insert(
                        "INSERT INTO lab_expenses (expense_date, expense_datetime, shift_id, description, amount, payment_status, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?)",
                        [$payDate, $expDt, $expShiftId, $expDesc, $shareVal, $payMode, $uid]
                    );
                }
                db_commit();
            } catch (Throwable $ex) {
                db_rollback();
                throw $ex;
            }
            audit_log($isDr ? 'LAB_DR_SHARE_PAID' : 'LAB_SHARE_PAID', 'laboratory', $eid, (string)$row['slip_no'], null, [
                'share' => $shareVal,
                'mode' => $payMode,
                'pay_date' => $payDate,
                'same_window' => $sameDayShift,
            ]);
            set_flash(
                'success',
                "{$shareLabel} (" . format_money($shareVal) . " {$payMode}) for Slip #{$row['slip_no']} "
                . ($sameDayShift ? 'marked Paid & deducted from this sheet.' : ('settled & deducted from ' . format_date($payDate) . ' Lab Expense (original sheet cash preserved).'))
            );
        } elseif ($action === 'void_lab_entry') {
            $eid = (int)($_POST['entry_id'] ?? 0);
            $oldVoid = db_fetch_one("SELECT shift_id, entry_datetime FROM lab_test_entries WHERE id = ? AND is_deleted = 0", [$eid], 'i');
            if ($oldVoid) {
                bbms_assert_shift_mutable(!empty($oldVoid['shift_id']) ? (int)$oldVoid['shift_id'] : null, (string)$oldVoid['entry_datetime']);
            }
            db_exec("UPDATE lab_test_entries SET is_deleted = 1 WHERE id = ?", [$eid], 'i');
            audit_log('LAB_ENTRY_VOIDED', 'laboratory', $eid, '');
            set_flash('info', 'Lab entry removed from register.');
        } elseif ($action === 'add_lab_expense') {
            if ($retShiftId > 0) {
                bbms_assert_shift_mutable($retShiftId);
            }
            $desc = trim((string)($_POST['expense_desc'] ?? ''));
            $amt = round((float)($_POST['expense_amount'] ?? 0), 2);
            $expStatusRaw = (string)($_POST['expense_status'] ?? 'Paid');
            $payStat = in_array($expStatusRaw, ['Paid', 'Due', 'Online'], true) ? $expStatusRaw : 'Paid';
            $expDate = bbms_parse_date($retDate, $todayStr) ?: $todayStr;
            if ($desc === '') {
                throw new RuntimeException('Please enter Lab Expense description.');
            }
            if ($amt <= 0) {
                throw new RuntimeException('Please enter Lab Expense amount greater than 0.');
            }
            $linkShiftId = ($expDate === $todayStr && $openShift) ? (int)$openShift['id'] : null;
            $expDt = ($expDate === $todayStr) ? date('Y-m-d H:i:s') : ($expDate . ' ' . date('H:i:s'));
            $expId = db_insert(
                "INSERT INTO lab_expenses (expense_date, expense_datetime, shift_id, description, amount, payment_status, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)",
                [$expDate, $expDt, $linkShiftId, $desc, $amt, $payStat, $uid]
            );
            audit_log('LAB_EXPENSE_ADDED', 'laboratory', $expId, $desc, null, ['amount' => $amt, 'status' => $payStat]);
            set_flash('success', "Lab Expense added ({$desc}: " . format_money($amt) . " [{$payStat}]).");
        } elseif ($action === 'edit_lab_expense') {
            $expId = (int)($_POST['expense_id'] ?? 0);
            $oldExp = db_fetch_one("SELECT * FROM lab_expenses WHERE id = ? AND is_deleted = 0", [$expId], 'i');
            if (!$oldExp) {
                throw new RuntimeException('Lab expense not found.');
            }
            bbms_assert_shift_mutable(!empty($oldExp['shift_id']) ? (int)$oldExp['shift_id'] : null, (string)$oldExp['expense_datetime']);
            $desc = trim((string)($_POST['expense_desc'] ?? ''));
            $amt = round((float)($_POST['expense_amount'] ?? 0), 2);
            $expStatusRaw = (string)($_POST['expense_status'] ?? $oldExp['payment_status']);
            $payStat = in_array($expStatusRaw, ['Paid', 'Due', 'Online', 'Settled'], true) ? $expStatusRaw : 'Paid';
            if ($desc === '' || $amt <= 0) {
                throw new RuntimeException('Please enter a valid expense description and amount.');
            }
            db_exec(
                "UPDATE lab_expenses SET description = ?, amount = ?, payment_status = ? WHERE id = ?",
                [$desc, $amt, $payStat, $expId],
                'sdsi'
            );
            audit_log('LAB_EXPENSE_EDITED', 'laboratory', $expId, $desc, json_encode($oldExp), ['amount' => $amt, 'status' => $payStat]);
            set_flash('success', "Updated Lab Expense ({$desc}: " . format_money($amt) . ").");
        } elseif ($action === 'mark_lab_expense_paid') {
            $expId = (int)($_POST['expense_id'] ?? 0);
            $expRow = db_fetch_one("SELECT * FROM lab_expenses WHERE id = ? AND is_deleted = 0", [$expId], 'i');
            if (!$expRow) {
                throw new RuntimeException('Lab expense not found.');
            }
            if (($expRow['payment_status'] ?? '') !== 'Due') {
                throw new RuntimeException('This expense is not marked Due.');
            }
            $payModeRaw = (string)($_POST['pay_mode'] ?? 'Paid');
            $payMode = in_array($payModeRaw, ['Paid', 'Online'], true) ? $payModeRaw : 'Paid';
            $payDate = bbms_parse_date((string)($_POST['pay_date'] ?? ''), $todayStr) ?: $todayStr;
            $sameDayShift = ($expRow['expense_date'] === $payDate)
                && ($payDate !== $todayStr || !$openShift || (int)($expRow['shift_id'] ?? 0) === (int)$openShift['id']);

            db_begin();
            try {
                if ($sameDayShift) {
                    db_exec("UPDATE lab_expenses SET payment_status = ? WHERE id = ?", [$payMode, $expId], 'si');
                } else {
                    $descNote = mb_substr(trim((string)$expRow['description']) . " [Settled on " . format_date($payDate) . " via " . ($payMode === 'Online' ? 'Online' : 'Cash') . "]", 0, 240);
                    db_exec("UPDATE lab_expenses SET payment_status = 'Settled', description = ? WHERE id = ?", [$descNote, $expId], 'si');
                    $expShiftId = ($payDate === $todayStr && $openShift) ? (int)$openShift['id'] : null;
                    $expDt = ($payDate === $todayStr) ? date('Y-m-d H:i:s') : ($payDate . ' ' . date('H:i:s'));
                    $newDesc = mb_substr("Due Expense Paid (" . format_date($expRow['expense_date']) . "): " . (string)$expRow['description'], 0, 240);
                    db_insert(
                        "INSERT INTO lab_expenses (expense_date, expense_datetime, shift_id, description, amount, payment_status, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?)",
                        [$payDate, $expDt, $expShiftId, $newDesc, (float)$expRow['amount'], $payMode, $uid]
                    );
                }
                db_commit();
            } catch (Throwable $ex) {
                db_rollback();
                throw $ex;
            }
            audit_log('LAB_EXPENSE_PAID', 'laboratory', $expId, (string)$expRow['description'], null, [
                'mode' => $payMode,
                'pay_date' => $payDate,
                'same_window' => $sameDayShift,
            ]);
            set_flash(
                'success',
                "Lab Expense '{$expRow['description']}' (" . format_money($expRow['amount']) . " {$payMode}) "
                . ($sameDayShift ? 'marked Paid.' : ('settled on ' . format_date($payDate) . ' (original sheet cash preserved).'))
            );
        } elseif ($action === 'void_lab_expense') {
            $expId = (int)($_POST['expense_id'] ?? 0);
            $oldExp = db_fetch_one("SELECT shift_id, expense_datetime, description, amount FROM lab_expenses WHERE id = ? AND is_deleted = 0", [$expId], 'i');
            if ($oldExp) {
                bbms_assert_shift_mutable(!empty($oldExp['shift_id']) ? (int)$oldExp['shift_id'] : null, (string)$oldExp['expense_datetime']);
            }
            db_exec("UPDATE lab_expenses SET is_deleted = 1 WHERE id = ?", [$expId], 'i');
            audit_log('LAB_EXPENSE_VOIDED', 'laboratory', $expId, (string)($oldExp['description'] ?? ''));
            set_flash('info', 'Lab Expense removed.');
        } elseif ($action === 'deduct_lab_consumables') {
            $qtyMap = $_POST['lab_cons_qty'] ?? [];
            $consNote = trim((string)($_POST['cons_note'] ?? ''));
            $noteTag = 'Lab Register (' . format_date($retDate) . ')' . ($consNote !== '' ? ' — ' . $consNote : '');
            $deductedLabels = [];
            if (is_array($qtyMap)) {
                foreach ($qtyMap as $rawCid => $rawQty) {
                    $cid = (int)$rawCid;
                    $q = (int)$rawQty;
                    if ($cid > 0 && $q > 0) {
                        $adj = bbms_adjust_consumable_stock($cid, 'out', $q, $noteTag, $uid);
                        $deductedLabels[] = $adj['name'] . ' x' . $q;
                    }
                }
            }
            if (empty($deductedLabels)) {
                throw new RuntimeException('Please enter quantity (1 or more) for at least one Consumable Item.');
            }
            set_flash('success', 'Lab Consumables deducted: ' . implode(', ', $deductedLabels) . '.');
        } elseif ($action === 'reverse_lab_consumable') {
            $movId = (int)($_POST['movement_id'] ?? 0);
            if ($movId > 0) {
                db_begin();
                try {
                    $mv = db_fetch_one("SELECT * FROM consumable_movements WHERE id = ? FOR UPDATE", [$movId], 'i');
                    if (!$mv) {
                        throw new RuntimeException('Consumable movement not found or already reversed.');
                    }
                    $cid = (int)$mv['consumable_id'];
                    $delta = (int)$mv['qty_change'];
                    $ci = db_fetch_one("SELECT id, item_name, quantity FROM consumable_items WHERE id = ? FOR UPDATE", [$cid], 'i');
                    if ($ci) {
                        $restoredQty = max(0, (int)$ci['quantity'] - $delta);
                        db_exec("UPDATE consumable_items SET quantity = ? WHERE id = ?", [$restoredQty, $cid], 'ii');
                    }
                    db_exec("DELETE FROM consumable_movements WHERE id = ?", [$movId], 'i');
                    audit_log('CONSUMABLE_MOVEMENT_REVERSED', 'laboratory', $cid, (string)($ci['item_name'] ?? 'Consumable'), ['qty_change' => $delta], ['reversed_movement_id' => $movId]);
                    db_commit();
                    set_flash('info', 'Lab Consumable entry reversed & stock restored.');
                } catch (Throwable $ex) {
                    db_rollback();
                    throw $ex;
                }
            }
        }
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
    }
    redirect($backUrl);
}

$labData = bbms_lab_get_summary($viewDate, $sinceDt, $untilDt, $scopeShiftId);
$entries = $labData['entries'];
$labExpenses = $labData['expenses'];
$lt = $labData['totals'];
$nextSlipNo = $labData['next_slip_no'];

$labConsumables = bbms_get_consumables();
$labConsWhere = "cm.movement_type = 'Used' AND cm.notes LIKE 'Lab Register%'";
$labConsParams = [];
if ($sinceDt !== null) {
    $labConsWhere .= " AND cm.created_at >= ?";
    $labConsParams[] = $sinceDt;
    if ($untilDt !== null) {
        $labConsWhere .= " AND cm.created_at <= ?";
        $labConsParams[] = $untilDt;
    }
} else {
    $labConsWhere .= " AND DATE(cm.created_at) = ?";
    $labConsParams[] = $viewDate;
}
$labConsUsedRows = db_fetch_all(
    "SELECT cm.*, ci.item_name, ci.unit_label, COALESCE(u.full_name, 'Staff') AS staff_name
     FROM consumable_movements cm
     INNER JOIN consumable_items ci ON ci.id = cm.consumable_id
     LEFT JOIN users u ON u.id = cm.user_id
     WHERE {$labConsWhere}
     ORDER BY cm.id DESC",
    $labConsParams
);
$labConsUsedQtyTotal = 0;
foreach ($labConsUsedRows as $lcr) {
    $labConsUsedQtyTotal += abs((int)$lcr['qty_change']);
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $csvRows = [];
    foreach ($entries as $r) {
        $csvRows[] = [
            $r['slip_no'],
            $r['patient_name'],
            $r['age_sex'],
            $r['test_procedure'],
            $r['ref_by'],
            $r['dr_name'],
            $r['payment_status'],
            number_format((float)$r['due_amount'], 2, '.', ''),
            number_format((float)$r['share_amount'], 2, '.', ''),
            number_format((float)($r['dr_share_amount'] ?? 0), 2, '.', ''),
            number_format((float)$r['received_amount'], 2, '.', ''),
        ];
    }
    stream_csv(
        'lab_register_' . $viewDate . '.csv',
        ['Slip No', 'Pt Name', 'Age/Sex', 'Test / Procedure', 'Ref By', 'DR Name', 'Paid/Due', 'Due (Lenay Hain)', 'Ref Share (Denay Hain)', 'Doctor Share (Denay Hain)', 'Received Amount'],
        $csvRows
    );
}

$testPresets = [
    'CBC',
    'Blood Grouping & Rh',
    'Cross Match',
    'HBsAg (ICT)',
    'Anti-HCV (ICT)',
    'HIV (ICT)',
    'Malaria (MP)',
    'Syphilis (VDRL)',
    'Dengue NS1 / IgG / IgM',
    'Typhidot',
    'LFTs',
    'RFTs',
    'Blood Sugar (BSR / BSF)',
    'Urine C/E',
    'CRP',
    'PT / APTT',
];

$savedRefListRaw = db_fetch_all("SELECT DISTINCT TRIM(ref_by) AS nm FROM lab_test_entries WHERE is_deleted = 0 AND TRIM(COALESCE(ref_by, '')) != '' ORDER BY nm ASC");
$savedDrListRaw = db_fetch_all("SELECT DISTINCT TRIM(dr_name) AS nm FROM lab_test_entries WHERE is_deleted = 0 AND TRIM(COALESCE(dr_name, '')) != '' ORDER BY nm ASC");
$savedRefNames = array_values(array_unique(array_filter(array_map(static fn($r) => (string)$r['nm'], $savedRefListRaw))));
$savedDrNames = array_values(array_unique(array_filter(array_map(static fn($r) => (string)$r['nm'], $savedDrListRaw))));
sort($savedRefNames, SORT_NATURAL | SORT_FLAG_CASE);
sort($savedDrNames, SORT_NATURAL | SORT_FLAG_CASE);

$mainSheetUrl = 'pages/daily_report.php';
if ($useShiftScope && $scopeShiftId > 0) {
    $mainSheetUrl .= '?scope=shift&shift_id=' . $scopeShiftId;
} elseif ($hasExplicitDate || !$openShift) {
    $mainSheetUrl .= '?scope=day&date=' . urlencode($viewDate);
}

$page_title = 'Lab Register & Cash Sheet (لیب رجسٹر)';
$page_subtitle = 'Slip No, Pt Name, Age/Sex, Test/Procedure, Ref By, DR Name, Paid/Due/Online, Share, Received Amount, Lab Expense & Final Amount';
$breadcrumbs = [['label' => 'Laboratory', 'url' => url('pages/laboratory.php')], ['label' => 'Lab Register & Cash Sheet']];
$labFileSafe = preg_replace('/[^A-Za-z0-9_-]+/', '_', $viewDate);
$waLabLines = [
    '*' . bbms_center_title() . '*',
    'LAB REGISTER & CASH SHEET (' . format_date($viewDate) . ')',
    'Entries: ' . count($entries) . ' | Cash Received: ' . format_money($lt['cash_received']) . (($lt['online_received'] ?? 0) > 0 ? ' | Online: ' . format_money($lt['online_received']) : ''),
    'Lab Expense: ' . format_money($lt['expense_total']) . ' | Ref Share: ' . format_money($lt['share_total']) . ' | Dr Share: ' . format_money($lt['dr_share_total'] ?? 0) . ' | Due: ' . format_money($lt['due_amount']),
    'Final Amount (Cash in Hand): ' . format_money($lt['final_amount']),
];
if (!empty($entries)) {
    $waLabLines[] = '--- Recent Entries ---';
    foreach (array_slice($entries, 0, 8) as $er) {
        $waLabLines[] = '#' . $er['slip_no'] . ' ' . $er['patient_name'] . ' (' . $er['test_procedure'] . ') - ' . $er['payment_status'] . ' ' . format_money($er['received_amount']);
    }
}
$waLabMsg = implode("\n", $waLabLines);
$waLabHref = 'https://wa.me/?text=' . rawurlencode($waLabMsg);

$page_actions = '<div class="d-flex gap-2 flex-wrap bbms-no-print">'
    . '<a href="' . e(url($mainSheetUrl)) . '" class="btn btn-sm btn-outline-dark"><i class="bi bi-arrow-left-circle me-1"></i>Main Shift Sheet</a>'
    . '<a href="' . e(url('pages/lab_history.php?view=due')) . '" class="btn btn-sm btn-danger fw-semibold" id="btnLabDueListTop"><i class="bi bi-exclamation-circle me-1"></i>Due List</a>'
    . '<a href="' . e(url('pages/lab_history.php')) . '" class="btn btn-sm btn-outline-primary fw-semibold" id="btnLabHistoryTop"><i class="bi bi-clock-history me-1"></i>History / Search</a>'
    . '<a href="' . e(url('pages/lab_register.php?date=' . urlencode($viewDate) . '&scope=' . ($useShiftScope ? 'shift' : 'day') . ($scopeShiftId ? '&shift_id=' . $scopeShiftId : '') . '&export=csv')) . '" class="btn btn-sm btn-outline-success"><i class="bi bi-file-earmark-spreadsheet me-1"></i>CSV</a>'
    . '<button type="button" onclick="window.print()" class="btn btn-sm btn-dark"><i class="bi bi-printer me-1"></i>Print Lab Sheet</button>'
    . '</div>';

include __DIR__ . '/../includes/layout_start.php';
?>
<style>
@page { size: A4 landscape; margin: 7mm 8mm; }
@media print {
    html, body { font-size: 10px !important; background: #fff !important; }
    .bbms-shell, .bbms-main, .bbms-content { display: block !important; margin: 0 !important; padding: 0 !important; animation: none !important; opacity: 1 !important; transform: none !important; }
    #lrSheetTable th, #lrSheetTable td { padding: 3px 5px !important; font-size: 10px !important; border-color: #000 !important; color: #000 !important; }
    #lrExpenseTable th, #lrExpenseTable td { padding: 3px 5px !important; font-size: 10px !important; border-color: #000 !important; color: #000 !important; }
    .bbms-card { margin-bottom: 6px !important; box-shadow: none !important; }
}
</style>

<!-- Date / Shift Filter Bar -->
<div class="bbms-card p-3 mb-3 bbms-no-print">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div class="d-flex align-items-center flex-wrap gap-2">
            <?php if ($useShiftScope): ?>
                <span class="badge <?= $isShiftClosed ? 'bg-secondary' : 'bg-primary' ?>">
                    <?= $isShiftClosed ? 'CLOSED &amp; LOCKED SHIFT' : 'ACTIVE SHIFT' ?>: <?= e($selectedShift['shift_code']) ?>
                    (<?= e($selectedShift['dept_scope'] ?? 'All') ?>)
                </span>
                <span class="small fw-semibold"><?= e($selectedShift['staff_name']) ?> (<?= e(format_datetime($selectedShift['started_at'])) ?>)</span>
                <?php if ($isShiftClosed): ?>
                    <span class="badge bg-success-subtle text-success border">Closing Cash: <?= format_money($selectedShift['closing_cash']) ?> &rarr; <?= e($selectedShift['handover_to'] ?: 'Handed Over') ?></span>
                    <?php if (is_admin() && !$adminUnlocked): ?>
                        <a href="<?= e(url('pages/lab_register.php?scope=shift&shift_id=' . (int)$selectedShift['id'] . '&admin_unlock=1')) ?>" class="btn btn-sm btn-outline-warning text-dark py-0 px-2">Admin Edit Mode</a>
                    <?php elseif ($adminUnlocked): ?>
                        <a href="<?= e(url('pages/lab_register.php?scope=shift&shift_id=' . (int)$selectedShift['id'])) ?>" class="btn btn-sm btn-dark py-0 px-2">Lock View Back</a>
                    <?php endif; ?>
                <?php endif; ?>
                <a href="<?= e(url('pages/lab_register.php?scope=day&date=' . urlencode($viewDate))) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2">View Full Day</a>
            <?php else: ?>
                <span class="badge bg-dark">DATE VIEW: <?= e(format_date($viewDate)) ?></span>
                <?php if ($openShift): ?>
                <a href="<?= e(url('pages/lab_register.php')) ?>" class="btn btn-sm btn-outline-primary py-0 px-2">Back to Active Shift (<?= e($openShift['shift_code']) ?>)</a>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <div class="d-flex gap-2 align-items-center flex-wrap">
            <?php if (!$openShift): ?>
            <form method="post" class="d-flex gap-1 align-items-center">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="start_lab_shift">
                <input type="number" step="0.01" min="0" name="opening_cash" value="0" class="form-control form-control-sm" style="width:95px;" title="Opening Float (0)" placeholder="Float">
                <button type="submit" class="btn btn-sm btn-success fw-semibold text-nowrap"><i class="bi bi-play-circle me-1"></i>Start My Shift</button>
            </form>
            <?php elseif ($useShiftScope && !$isShiftClosed && ((int)$selectedShift['started_by'] === $uid || is_admin())):
                $labHandoverUsers = db_fetch_all("SELECT id, full_name, username FROM users WHERE is_deleted = 0 AND status = 'active' AND id != ? ORDER BY full_name ASC", [$uid], 'i');
            ?>
            <form method="post" class="d-flex gap-1 align-items-center" onsubmit="window.print(); return confirm('Print Lab Sheet & close/handover your shift?');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="close_lab_shift">
                <input type="hidden" name="shift_id" value="<?= (int)$selectedShift['id'] ?>">
                <select name="handover_to" class="form-select form-select-sm" style="width:165px;" required>
                    <option value="">Handover To...</option>
                    <?php foreach ($labHandoverUsers as $lhu): ?>
                    <option value="<?= e($lhu['full_name']) ?>"><?= e($lhu['full_name']) ?></option>
                    <?php endforeach; ?>
                    <option value="Doctor Sahib (Owner)">Doctor Sahib (Owner)</option>
                </select>
                <button type="submit" class="btn btn-sm btn-dark fw-semibold text-nowrap"><i class="bi bi-lock-fill me-1"></i>Print &amp; Close Shift</button>
            </form>
            <?php endif; ?>
            <form method="get" class="d-flex gap-2 align-items-center">
                <input type="hidden" name="scope" value="day">
                <input type="text" name="date" data-pk-date="1" class="form-control form-control-sm" style="width:125px;" value="<?= e(date('d/m/Y', strtotime($viewDate))) ?>" placeholder="DD/MM/YYYY">
                <button type="submit" class="btn btn-sm btn-blood">Go</button>
            </form>
        </div>
    </div>
    <?php if ($isClosedShiftReadOnly): ?>
    <div class="alert alert-secondary small py-1 px-2 mt-2 mb-0">
        <i class="bi bi-shield-lock-fill me-1"></i>
        <strong>Locked Handover Sheet:</strong> This shift is closed and locked (cannot be altered by staff). Only Administrator can unlock for audited adjustment.
    </div>
    <?php endif; ?>
</div>

<!-- Print Header -->
<div class="d-none d-print-block mb-2 border-bottom pb-1" id="lrPrintHeader">
    <div class="d-flex justify-content-between align-items-end">
        <div>
            <h5 class="mb-0 fw-bold"><?= e(bbms_center_title()) ?> — Daily Lab Register Sheet</h5>
            <div class="small text-muted">
                Date: <strong><?= e(format_date($viewDate)) ?></strong>
                <?php if ($useShiftScope): ?> &bull; Shift: <strong><?= e($selectedShift['shift_code']) ?> (<?= e($selectedShift['staff_name']) ?>)</strong><?php endif; ?>
            </div>
        </div>
        <div class="small text-muted">Printed: <?= e(date('d/m/Y h:i A')) ?></div>
    </div>
</div>

<?php if (!$isClosedShiftReadOnly): ?>
<!-- Quick Add Lab Test Entry -->
<div class="bbms-card p-3 mb-3 border border-primary-subtle bbms-no-print">
    <div class="fw-bold small text-primary mb-2"><i class="bi bi-plus-circle-fill me-1"></i>Add Lab Test / Procedure Entry (نیا لیب ٹیسٹ درج کریں)</div>
    <form method="post" class="row g-2 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_lab_entry">
        <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
        <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
        <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">

        <div class="col-4 col-md-1">
            <label class="form-label small fw-semibold mb-1">Slip No</label>
            <input type="text" name="slip_no" class="form-control form-control-sm fw-bold" value="<?= e($nextSlipNo) ?>" required>
        </div>
        <div class="col-8 col-md-3">
            <label class="form-label small fw-semibold mb-1">Pt Name *</label>
            <input type="text" name="patient_name" class="form-control form-control-sm" placeholder="Patient Full Name *" required>
        </div>
        <div class="col-5 col-md-1">
            <label class="form-label small fw-semibold mb-1" for="lrPtAge">Age</label>
            <input type="text" inputmode="numeric" name="patient_age" id="lrPtAge" class="form-control form-control-sm" value="" placeholder="Age">
        </div>
        <div class="col-7 col-md-2">
            <label class="form-label small fw-semibold mb-1" for="lrPtSex">Sex</label>
            <select name="patient_sex" id="lrPtSex" class="form-select form-select-sm" data-no-search="1">
                <option value="">-- Select --</option>
                <option value="Male">Male</option>
                <option value="Female">Female</option>
                <option value="Other">Other</option>
            </select>
        </div>
        <div class="col-7 col-md-3">
            <label class="form-label small fw-semibold mb-1">Test / Procedure *</label>
            <input type="text" name="test_procedure" list="lrTestPresets" class="form-control form-control-sm" placeholder="e.g. CBC, LFTs, Grouping *" required>
            <datalist id="lrTestPresets">
                <?php foreach ($testPresets as $tp): ?><option value="<?= e($tp) ?>"><?php endforeach; ?>
            </datalist>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Ref By</label>
            <select id="lrRefBySel" class="form-select form-select-sm" data-searchable="1">
                <option value="">Self / Walk-in</option>
                <option value="__new__">+ Add New Ref By...</option>
                <?php foreach ($savedRefNames as $rn): ?>
                <option value="<?= e($rn) ?>"><?= e($rn) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="ref_by" id="lrRefByIn" class="form-control form-control-sm mt-1 d-none" placeholder="Enter new Ref By name *">
        </div>

        <div class="col-6 col-md-3">
            <label class="form-label small fw-semibold mb-1">DR Name (Ultrasound / U/S)</label>
            <select id="lrDrNameSel" class="form-select form-select-sm" data-searchable="1">
                <option value="">-- Select / Optional --</option>
                <option value="__new__">+ Add New Doctor (U/S)...</option>
                <?php foreach ($savedDrNames as $dn): ?>
                <option value="<?= e($dn) ?>"><?= e($dn) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="dr_name" id="lrDrNameIn" class="form-control form-control-sm mt-1 d-none" placeholder="Enter new Doctor (U/S) name *">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold mb-1">Paid / Due</label>
            <select name="payment_status" id="lrPayStatus" class="form-select form-select-sm" data-no-search="1">
                <option value="Paid">Paid (نقد)</option>
                <option value="Due">Due (لینے ہیں)</option>
                <option value="Online">Online (آن لائن)</option>
                <option value="Partial">Partial (کچھ نقد + کچھ بقایا)</option>
            </select>
        </div>
        <div class="col-6 col-md-2 d-none" id="lrTotalWrap">
            <label class="form-label small fw-semibold text-dark mb-1">Total Fee * (کل فیس)</label>
            <input type="number" step="0.01" min="0" name="total_fee" id="lrTotalFee" class="form-control form-control-sm fw-bold border-dark-subtle" placeholder="e.g. 2000">
        </div>
        <div class="col-6 col-md-2" id="lrRecWrap">
            <label class="form-label small fw-semibold mb-1">Received Amt *</label>
            <input type="number" step="0.01" min="0" name="received_amount" id="lrRecAmt" class="form-control form-control-sm fw-bold" placeholder="0">
        </div>
        <div class="col-6 col-md-2 d-none" id="lrDueWrap">
            <label class="form-label small fw-semibold text-primary mb-1">Due Amt (لینے ہیں) *</label>
            <input type="number" step="0.01" min="0" name="due_amount" id="lrDueAmt" class="form-control form-control-sm fw-bold border-primary" placeholder="0">
        </div>
        <input type="hidden" name="share_amount" value="0">
        <input type="hidden" name="dr_share_amount" value="0">
        <div class="col-12 col-md-3 ms-auto">
            <button type="submit" class="btn btn-sm btn-primary w-100 fw-semibold"><i class="bi bi-check2-circle me-1"></i>Add to Lab Sheet</button>
        </div>
    </form>
    <script>
    (function(){
        function bindCombo(selId, inpId) {
            const sel = document.getElementById(selId);
            const inp = document.getElementById(inpId);
            if (!sel || !inp) return;
            sel.addEventListener('change', function(){
                if (this.value === '__new__') {
                    inp.classList.remove('d-none');
                    inp.value = '';
                    inp.focus();
                } else {
                    inp.classList.add('d-none');
                    inp.value = this.value;
                }
            });
        }
        bindCombo('lrRefBySel', 'lrRefByIn');
        bindCombo('lrDrNameSel', 'lrDrNameIn');
    })();
    </script>
</div>
<?php endif; ?>

<!-- Main Lab Sheet Table (Mirrors Handwritten Register Columns) -->
<div class="bbms-card mb-3" id="lrMainSheetCard">
    <div class="bbms-card-header bg-light fw-bold">
        <span><i class="bi bi-table text-primary me-2"></i>Lab Tests &amp; Procedures Sheet (<?= count($entries) ?> Entries)</span>
        <div class="d-flex align-items-center gap-2">
            <a href="<?= e(url('pages/lab_history.php')) ?>" class="btn btn-sm btn-outline-primary py-0 px-2 bbms-no-print" id="btnLabHistoryCard"><i class="bi bi-clock-history me-1"></i>History</a>
            <?php $ltNetInHand = round((float)$lt['received_amount'] - (float)$lt['share_paid'] - (float)($lt['dr_share_paid'] ?? 0), 2); ?>
            <span class="badge bg-primary-subtle text-primary">Received: <?= format_money($lt['received_amount']) ?></span>
            <span class="badge bg-success-subtle text-success border border-success-subtle">Net (In Hand): <?= format_money($ltNetInHand) ?></span>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered table-hover align-middle mb-0 small" id="lrSheetTable">
            <thead class="table-light text-center">
                <tr>
                    <th style="width:65px;">Slip No</th>
                    <th class="text-start">Pt Name</th>
                    <th>Age / Sex</th>
                    <th class="text-start">Test / Procedure</th>
                    <th class="text-start">Ref By</th>
                    <th class="text-start">DR Name (U/S)</th>
                    <th class="text-end">Total Fee</th>
                    <th>Paid / Due</th>
                    <th class="text-end">Received</th>
                    <th class="text-end">Net (In Hand)</th>
                    <?php if (!$isClosedShiftReadOnly): ?><th class="bbms-no-print" style="width:175px;">Action</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($entries as $r):
                    $hasDue = (float)$r['due_amount'] > 0.009;
                    $shState = (int)($r['share_paid'] ?? 0);
                    $hasUnpaidShare = (float)$r['share_amount'] > 0.009 && $shState === 0;
                    $drShareVal = (float)($r['dr_share_amount'] ?? 0);
                    $dshState = (int)($r['dr_share_paid'] ?? 0);
                    $hasUnpaidDrShare = $drShareVal > 0.009 && $dshState === 0;
                    $isDueRecoveryRow = str_starts_with((string)$r['slip_no'], 'DUE-') && (float)$r['total_fee'] <= 0.009;
                    $isSettledLater = !$hasDue && (float)$r['received_amount'] <= 0.009 && (float)$r['total_fee'] > 0.009 && stripos((string)($r['notes'] ?? ''), 'Due') !== false;
                    $hasLaterSettlementNote = $isSettledLater || $shState === 2 || $dshState === 2;
                    $effTotalFee = ((float)$r['total_fee'] > 0) ? (float)$r['total_fee'] : ((float)$r['received_amount'] + (float)$r['due_amount']);
                    $paidRefRow = ($shState === 1) ? (float)$r['share_amount'] : 0.0;
                    $paidDrRow = ($dshState === 1) ? $drShareVal : 0.0;
                    $rowNetInHand = round((float)$r['received_amount'] - $paidRefRow - $paidDrRow, 2);
                ?>
                <tr>
                    <td class="text-center fw-bold"><code><?= e($r['slip_no']) ?></code></td>
                    <td class="fw-semibold"><?= e($r['patient_name']) ?></td>
                    <td class="text-center text-muted"><?= e($r['age_sex'] ?: '—') ?></td>
                    <td>
                        <?= e($r['test_procedure']) ?>
                        <?php if (!empty($r['notes']) && $hasLaterSettlementNote): ?>
                        <div class="text-muted" style="font-size:0.7rem;"><?= e($r['notes']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><?= e($r['ref_by'] ?: '—') ?></td>
                    <td><?= e($r['dr_name'] ?: '—') ?></td>
                    <td class="text-end fw-semibold"><?= $isDueRecoveryRow ? '<span class="badge bg-info-subtle text-dark border">Due Recovery</span>' : format_money($effTotalFee) ?></td>
                    <td class="text-center">
                        <?php if ($isSettledLater): ?>
                            <span class="badge bg-info-subtle text-dark border">Settled Later</span>
                        <?php elseif ($r['payment_status'] === 'Paid'): ?>
                            <span class="badge bg-success-subtle text-success">Paid</span>
                        <?php elseif ($r['payment_status'] === 'Online'): ?>
                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Online</span>
                        <?php elseif ($r['payment_status'] === 'Due'): ?>
                            <span class="badge bg-primary-subtle text-primary">Due (<?= format_money($r['due_amount']) ?>)</span>
                        <?php else: ?>
                            <span class="badge bg-warning-subtle text-dark border border-warning-subtle">Partial &bull; Due: <?= format_money($r['due_amount']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end fw-semibold"><?= format_money($r['received_amount']) ?></td>
                    <td class="text-end fw-bold text-success"><?= format_money($rowNetInHand) ?></td>
                    <?php if (!$isClosedShiftReadOnly): ?>
                    <td class="text-end bbms-no-print">
                        <div class="d-inline-flex gap-1 align-items-center flex-wrap justify-content-end">
                            <?php if ($hasDue): ?>
                            <button type="button"
                                    class="btn btn-sm btn-primary py-0 px-2 text-nowrap lr-btn-collect"
                                    data-id="<?= (int)$r['id'] ?>"
                                    data-slip="<?= e($r['slip_no']) ?>"
                                    data-patient="<?= e($r['patient_name']) ?>"
                                    data-test="<?= e($r['test_procedure']) ?>"
                                    data-entry-date="<?= e($r['entry_date']) ?>"
                                    data-entry-date-disp="<?= e(format_date($r['entry_date'])) ?>"
                                    data-due="<?= e(number_format((float)$r['due_amount'], 2, '.', '')) ?>"
                                    title="Safely Collect Remaining Due (with Confirmation)">
                                <i class="bi bi-cash-coin me-1"></i>Collect
                            </button>
                            <?php endif; ?>
                            <?php if ($hasUnpaidShare): ?>
                            <button type="button"
                                    class="btn btn-sm btn-outline-danger py-0 px-1 text-nowrap lr-btn-confirm-action"
                                    data-action="mark_share_paid"
                                    data-entry-id="<?= (int)$r['id'] ?>"
                                    data-entry-date="<?= e($r['entry_date']) ?>"
                                    data-entry-date-disp="<?= e(format_date($r['entry_date'])) ?>"
                                    data-title="Confirm Ref By Share Payment"
                                    data-desc="Pay Ref By Share <?= e(format_money($r['share_amount'])) ?> (<?= e($r['ref_by'] ?: 'Referral') ?>) for Slip #<?= e($r['slip_no']) ?> (<?= e($r['patient_name']) ?>)?"
                                    data-btn-label="Confirm Pay Ref"
                                    data-btn-class="btn-danger"
                                    title="Mark Ref By Share Paid">Pay Ref</button>
                            <?php endif; ?>
                            <?php if ($hasUnpaidDrShare): ?>
                            <button type="button"
                                    class="btn btn-sm btn-outline-warning text-dark py-0 px-1 text-nowrap lr-btn-confirm-action"
                                    data-action="mark_dr_share_paid"
                                    data-entry-id="<?= (int)$r['id'] ?>"
                                    data-entry-date="<?= e($r['entry_date']) ?>"
                                    data-entry-date-disp="<?= e(format_date($r['entry_date'])) ?>"
                                    data-title="Confirm Doctor Share Payment"
                                    data-desc="Pay Doctor Share <?= e(format_money($drShareVal)) ?> (<?= e($r['dr_name'] ?: 'Doctor') ?>) for Slip #<?= e($r['slip_no']) ?> (<?= e($r['patient_name']) ?>)?"
                                    data-btn-label="Confirm Pay Dr"
                                    data-btn-class="btn-warning text-dark"
                                    title="Mark Doctor Share Paid">Pay Dr</button>
                            <?php endif; ?>
                            <button type="button"
                                    class="btn btn-sm btn-outline-dark py-0 px-1 lr-btn-edit-entry"
                                    data-id="<?= (int)$r['id'] ?>"
                                    data-slip="<?= e($r['slip_no']) ?>"
                                    data-patient="<?= e($r['patient_name']) ?>"
                                    data-agesex="<?= e($r['age_sex']) ?>"
                                    data-test="<?= e($r['test_procedure']) ?>"
                                    data-refby="<?= e($r['ref_by']) ?>"
                                    data-drname="<?= e($r['dr_name']) ?>"
                                    data-status="<?= e($r['payment_status']) ?>"
                                    data-total="<?= e(number_format((float)$r['total_fee'], 2, '.', '')) ?>"
                                    data-received="<?= e(number_format((float)$r['received_amount'], 2, '.', '')) ?>"
                                    data-due="<?= e(number_format((float)$r['due_amount'], 2, '.', '')) ?>"
                                    data-share="<?= e(number_format((float)$r['share_amount'], 2, '.', '')) ?>"
                                    data-share-paid="<?= $shState ?>"
                                    data-drshare="<?= e(number_format($drShareVal, 2, '.', '')) ?>"
                                    data-drshare-paid="<?= $dshState ?>"
                                    data-notes="<?= e($r['notes'] ?? '') ?>"
                                    title="Edit Lab Entry">
                                <i class="bi bi-pencil-square"></i>
                            </button>
                            <button type="button"
                                    class="btn btn-sm btn-outline-danger py-0 px-1 lr-btn-delete"
                                    data-action="void_lab_entry"
                                    data-id-name="entry_id"
                                    data-id-val="<?= (int)$r['id'] ?>"
                                    data-summary="Slip #<?= e($r['slip_no']) ?> — <?= e($r['patient_name']) ?> (<?= e($r['test_procedure']) ?> | Received: <?= e(format_money($r['received_amount'])) ?> | Due: <?= e(format_money($r['due_amount'])) ?>)"
                                    title="Safe Delete Lab Entry">
                                <i class="bi bi-trash"></i>
                            </button>
                        </div>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($entries)): ?>
                <tr><td colspan="<?= $isClosedShiftReadOnly ? 10 : 11 ?>" class="text-center text-muted py-4">No lab entries recorded for this period yet.</td></tr>
                <?php endif; ?>
            </tbody>
            <tfoot class="table-light fw-bold">
                <tr>
                    <td colspan="6" class="text-end">Totals:</td>
                    <td class="text-end"><?= format_money($lt['total_fee']) ?></td>
                    <td class="text-center text-primary">Due: <?= format_money($lt['due_amount']) ?></td>
                    <td class="text-end"><?= format_money($lt['received_amount']) ?></td>
                    <td class="text-end text-success"><?= format_money($ltNetInHand) ?></td>
                    <?php if (!$isClosedShiftReadOnly): ?><td class="bbms-no-print"></td><?php endif; ?>
                </tr>
            </tfoot>
        </table>
    </div>
</div>

<!-- Bottom Section: Lab Expense + Paid/Due (دینے ہیں / لینے ہیں) + Final Amount -->
<div class="row g-3" id="lrBottomSummaryRow">
    <div class="col-lg-7 d-flex flex-column gap-3">
        <div class="bbms-card">
            <div class="bbms-card-header py-2">
                <span><i class="bi bi-receipt-cutoff text-warning me-2"></i>Lab Expense (لیب خرچہ)</span>
                <span class="badge bg-danger-subtle text-danger"><?= format_money($lt['expense_total']) ?></span>
            </div>
            <div class="p-3">
                <?php if (!$isClosedShiftReadOnly): ?>
                <form method="post" class="row g-2 align-items-end mb-3 bbms-no-print">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_lab_expense">
                    <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                    <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
                    <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
                    <div class="col-12 col-md-5">
                        <label class="form-label small fw-semibold mb-1">Expense *</label>
                        <input type="text" name="expense_desc" class="form-control form-control-sm" placeholder="e.g. Outside Lab, Slides, EDTA..." required>
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label small fw-semibold mb-1">Amount (PKR) *</label>
                        <input type="number" step="0.01" min="1" name="expense_amount" class="form-control form-control-sm" placeholder="0" required>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Paid / Due</label>
                        <select name="expense_status" class="form-select form-select-sm" data-no-search="1">
                            <option value="Paid">Paid</option>
                            <option value="Due">Due (دینے ہیں)</option>
                            <option value="Online">Online</option>
                            <option value="Settled">Settled Later</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-2">
                        <button type="submit" class="btn btn-sm btn-warning text-dark fw-semibold w-100">Add</button>
                    </div>
                </form>
                <?php endif; ?>

                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle mb-0 small" id="lrExpenseTable">
                        <thead class="table-light">
                            <tr>
                                <th>Expense</th>
                                <th class="text-center">Paid / Due</th>
                                <th class="text-end">Amount</th>
                                <?php if (!$isClosedShiftReadOnly): ?><th class="bbms-no-print text-end" style="width:130px;">Action</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($labExpenses as $le): ?>
                            <tr>
                                <td class="fw-semibold"><?= e($le['description']) ?></td>
                                <td class="text-center">
                                    <?php if ($le['payment_status'] === 'Due'): ?>
                                    <span class="badge bg-danger-subtle text-danger">Due (دینے ہیں)</span>
                                    <?php elseif ($le['payment_status'] === 'Online'): ?>
                                    <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Online</span>
                                    <?php elseif ($le['payment_status'] === 'Settled'): ?>
                                    <span class="badge bg-info-subtle text-dark border">Settled Later</span>
                                    <?php else: ?>
                                    <span class="badge bg-success-subtle text-success">Paid</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end fw-bold text-danger"><?= format_money($le['amount']) ?></td>
                                <?php if (!$isClosedShiftReadOnly): ?>
                                <td class="text-end bbms-no-print">
                                    <div class="d-inline-flex gap-1 align-items-center justify-content-end">
                                        <?php if ($le['payment_status'] === 'Due'): ?>
                                        <button type="button"
                                                class="btn btn-sm btn-outline-success py-0 px-1 lr-btn-confirm-action"
                                                data-action="mark_lab_expense_paid"
                                                data-expense-id="<?= (int)$le['id'] ?>"
                                                data-entry-date="<?= e($le['expense_date']) ?>"
                                                data-entry-date-disp="<?= e(format_date($le['expense_date'])) ?>"
                                                data-title="Confirm Lab Expense Payment"
                                                data-desc="Pay Lab Expense '<?= e($le['description']) ?>' (<?= e(format_money($le['amount'])) ?>)?"
                                                data-btn-label="Confirm Paid"
                                                data-btn-class="btn-success"
                                                title="Mark Paid">Paid</button>
                                        <?php endif; ?>
                                        <button type="button"
                                                class="btn btn-sm btn-outline-dark py-0 px-1 lr-btn-edit-expense"
                                                data-id="<?= (int)$le['id'] ?>"
                                                data-desc="<?= e($le['description']) ?>"
                                                data-amount="<?= e(number_format((float)$le['amount'], 2, '.', '')) ?>"
                                                data-status="<?= e($le['payment_status']) ?>"
                                                title="Edit Lab Expense">
                                            <i class="bi bi-pencil-square"></i>
                                        </button>
                                        <button type="button"
                                                class="btn btn-sm btn-outline-danger py-0 px-1 lr-btn-delete"
                                                data-action="void_lab_expense"
                                                data-id-name="expense_id"
                                                data-id-val="<?= (int)$le['id'] ?>"
                                                data-summary="Expense: <?= e($le['description']) ?> — <?= e(format_money($le['amount'])) ?> (<?= e($le['payment_status']) ?>)"
                                                title="Safe Delete Expense">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </div>
                                </td>
                                <?php endif; ?>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($labExpenses)): ?>
                            <tr><td colspan="<?= $isClosedShiftReadOnly ? 3 : 4 ?>" class="text-center text-muted py-3">No lab expenses recorded.</td></tr>
                            <?php endif; ?>
                        </tbody>
                        <?php if (!empty($labExpenses)): ?>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td colspan="2" class="text-end">Total Expense:</td>
                                <td class="text-end text-danger"><?= format_money($lt['expense_total']) ?></td>
                                <?php if (!$isClosedShiftReadOnly): ?><td class="bbms-no-print"></td><?php endif; ?>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

        <!-- Collapsible Consumable Items Bar (Hidden until button clicked) -->
        <div class="bbms-card bbms-no-print" id="lrConsumablesCard">
            <div class="px-3 py-2 d-flex justify-content-between align-items-center flex-wrap gap-2 bg-light-subtle" id="lrConsumablesBar">
                <div class="d-flex align-items-center gap-2">
                    <span class="fw-bold small text-dark"><i class="bi bi-box2-heart text-primary me-1"></i>Consumable Items (لیب کنزیومیبلز)</span>
                    <?php if ($labConsUsedQtyTotal > 0): ?>
                    <span class="badge bg-primary"><?= (int)$labConsUsedQtyTotal ?> Used</span>
                    <?php else: ?>
                    <span class="badge bg-light text-muted border"><?= count($labConsumables) ?> Items</span>
                    <?php endif; ?>
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary fw-semibold py-0 px-2" id="lrToggleConsBtn" aria-expanded="false">
                    <i class="bi bi-chevron-down me-1"></i>Show Items
                </button>
            </div>
            <div class="p-3 border-top d-none" id="lrConsumablesBody">
                <?php if (!$isClosedShiftReadOnly): ?>
                <form method="post" class="mb-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="deduct_lab_consumables">
                    <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                    <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
                    <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
                    <div class="row g-2 mb-2">
                        <?php foreach ($labConsumables as $lc):
                            $lcId = (int)$lc['id'];
                            $lcAvail = (int)$lc['quantity'];
                        ?>
                        <div class="col-6 col-md-4">
                            <div class="border rounded p-2 bg-light-subtle h-100">
                                <div class="d-flex justify-content-between align-items-center gap-1 mb-1">
                                    <span class="small fw-semibold text-truncate" title="<?= e($lc['item_name']) ?>"><?= e($lc['item_name']) ?></span>
                                    <span class="badge <?= $lcAvail > 0 ? 'bg-secondary-subtle text-dark' : 'bg-danger-subtle text-danger' ?>" style="font-size:0.68rem;"><?= $lcAvail ?></span>
                                </div>
                                <input type="number" name="lab_cons_qty[<?= $lcId ?>]" class="form-control form-control-sm text-center py-0" value="0" min="0" max="<?= max(0, $lcAvail) ?>" <?= $lcAvail <= 0 ? 'disabled' : '' ?>>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <?php if (empty($labConsumables)): ?>
                        <div class="col-12 small text-muted">No active consumable items found.</div>
                        <?php endif; ?>
                    </div>
                    <div class="row g-2 align-items-center">
                        <div class="col-7 col-sm-8">
                            <input type="text" name="cons_note" class="form-control form-control-sm" placeholder="Optional note (e.g. Slides / EDTA tubes used)">
                        </div>
                        <div class="col-5 col-sm-4 d-grid">
                            <button type="submit" class="btn btn-sm btn-primary fw-semibold"><i class="bi bi-check2-circle me-1"></i>Save Used</button>
                        </div>
                    </div>
                </form>
                <?php endif; ?>

                <?php if (!empty($labConsUsedRows)): ?>
                <div class="table-responsive mt-2 pt-2 border-top">
                    <table class="table table-sm table-bordered align-middle mb-0 small">
                        <thead class="table-light">
                            <tr>
                                <th>Item Used</th>
                                <th class="text-center">Qty</th>
                                <th>Note</th>
                                <?php if (!$isClosedShiftReadOnly): ?><th class="text-end" style="width:80px;">Action</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($labConsUsedRows as $lcr): ?>
                            <tr>
                                <td class="fw-semibold"><?= e($lcr['item_name']) ?></td>
                                <td class="text-center fw-bold text-danger">-<?= abs((int)$lcr['qty_change']) ?> <?= e($lcr['unit_label']) ?></td>
                                <td class="small text-muted"><?= e($lcr['notes'] ?? '—') ?></td>
                                <?php if (!$isClosedShiftReadOnly): ?>
                                <td class="text-end">
                                    <form method="post" class="d-inline" onsubmit="return confirm('Reverse this consumable deduction and restore stock?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="reverse_lab_consumable">
                                        <input type="hidden" name="movement_id" value="<?= (int)$lcr['id'] ?>">
                                        <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                                        <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
                                        <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" style="font-size:0.72rem;"><i class="bi bi-arrow-counterclockwise"></i> Reverse</button>
                                    </form>
                                </td>
                                <?php endif; ?>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="bbms-card h-100 border-dark-subtle">
            <div class="bbms-card-header py-2 bg-light fw-bold">
                <span><i class="bi bi-calculator me-2"></i>Paid / Due &amp; Final Amount Summary</span>
            </div>
            <div class="p-3">
                <div class="row g-2 mb-3 text-center">
                    <div class="col-6">
                        <div class="border rounded p-2 khata-pay-bg khata-pay-border">
                            <div class="small fw-bold khata-pay">دینے ہیں (Payable Due)</div>
                            <div class="fs-5 fw-bold khata-pay"><?= format_money($lt['total_denay_hain']) ?></div>
                            <div class="text-muted" style="font-size:0.72rem;">Unpaid Ref/Dr Shares + Due Exp</div>
                        </div>
                    </div>
                    <div class="col-6">
                        <a href="<?= e(url('pages/lab_history.php?view=due')) ?>" class="d-block border rounded p-2 khata-rec-bg khata-rec-border text-decoration-none" title="Click to view ALL pending Lab Patient Dues">
                            <div class="small fw-bold khata-rec">لینے ہیں (Receivable Due)</div>
                            <div class="fs-5 fw-bold khata-rec"><?= format_money($lt['total_lenay_hain']) ?></div>
                            <div class="text-muted" style="font-size:0.72rem;">Patient Test Dues <i class="bi bi-box-arrow-up-right ms-1 bbms-no-print"></i></div>
                        </a>
                    </div>
                </div>

                <table class="table table-sm mb-2 small">
                    <tr>
                        <td class="text-muted">Cash Received (نقد)</td>
                        <td class="text-end fw-bold text-success">+ <?= format_money($lt['cash_received']) ?></td>
                    </tr>
                    <?php if (($lt['online_received'] ?? 0) > 0 || ($lt['expense_online'] ?? 0) > 0): ?>
                    <tr>
                        <td class="text-muted">Online Received (آن لائن)</td>
                        <td class="text-end fw-bold text-info-emphasis">+ <?= format_money($lt['online_received']) ?></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <td class="text-muted">Lab Expense (Cash)</td>
                        <td class="text-end fw-semibold text-danger">- <?= format_money($lt['expense_paid']) ?></td>
                    </tr>
                    <?php if (($lt['expense_online'] ?? 0) > 0): ?>
                    <tr>
                        <td class="text-muted">Lab Expense (Online)</td>
                        <td class="text-end fw-semibold text-info-emphasis">- <?= format_money($lt['expense_online']) ?></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <td class="text-muted">Ref By Share (Paid)</td>
                        <td class="text-end fw-semibold text-danger">- <?= format_money($lt['share_paid']) ?></td>
                    </tr>
                    <tr>
                        <td class="text-muted">Doctor Share (Paid)</td>
                        <td class="text-end fw-semibold text-danger">- <?= format_money($lt['dr_share_paid'] ?? 0) ?></td>
                    </tr>
                    <tr class="table-success border-top border-2">
                        <th class="fs-6">Final Amount (Cash in Hand)</th>
                        <th class="text-end fs-5 text-dark"><?= format_money($lt['final_amount']) ?></th>
                    </tr>
                    <?php if (($lt['online_received'] ?? 0) > 0 || ($lt['expense_online'] ?? 0) > 0): ?>
                    <tr class="table-light">
                        <td class="small fw-semibold text-info-emphasis">Online Balance (آن لائن نیٹ)</td>
                        <td class="text-end fw-bold text-info-emphasis"><?= format_money($lt['online_net']) ?></td>
                    </tr>
                    <?php endif; ?>
                </table>
                <div class="mt-2 pt-2 border-top d-flex justify-content-between align-items-center flex-wrap gap-2 bbms-no-print">
                    <?php if ($isLabDateLocked): ?>
                        <div class="small text-success fw-semibold">
                            <i class="bi bi-lock-fill me-1"></i>Sheet LOCKED by <strong><?= e($labLockInfo['locked_by'] ?? 'Staff') ?></strong>
                            <span class="text-muted fw-normal">(<?= e(format_datetime($labLockInfo['locked_at'] ?? '')) ?>)</span>
                        </div>
                        <?php if (is_admin()): ?>
                        <form method="post" class="d-inline" onsubmit="return confirm('Unlock Lab Sheet for <?= e(format_date($viewDate)) ?>?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="unlock_lab_sheet">
                            <input type="hidden" name="lock_date" value="<?= e($viewDate) ?>">
                            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-warning text-dark fw-semibold"><i class="bi bi-unlock me-1"></i>Unlock Sheet (Admin)</button>
                        </form>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="small text-muted"><i class="bi bi-shield-check me-1"></i>Verify cash in hand, print, then lock sheet:</span>
                        <form method="post" class="d-inline" onsubmit="return confirm('Lock Lab Sheet for <?= e(format_date($viewDate)) ?>?\n\nEntries: <?= (int)($lt['entry_count'] ?? 0) ?>\nTotal Expense: <?= e(format_money($lt['expense_total'] ?? 0)) ?>\nFinal Cash in Hand: <?= e(format_money($lt['final_amount'] ?? 0)) ?>\n\nAfter locking, staff cannot edit or delete entries on this date.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="lock_lab_sheet">
                            <input type="hidden" name="lock_date" value="<?= e($viewDate) ?>">
                            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
                            <button type="submit" class="btn btn-sm btn-danger fw-semibold"><i class="bi bi-lock-fill me-1"></i>Lock Sheet (شیٹ لاک کریں)</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- One-Click Return to Main Daily Stock & Shift Sheet + Download / WhatsApp / Share / Print -->
<div class="mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2 bbms-no-print" id="lrBackMainFooter">
    <a href="<?= e(url($mainSheetUrl)) ?>" class="btn btn-dark fw-semibold">
        <i class="bi bi-arrow-left-circle me-1"></i>Go to Main Sheet (Daily Stock &amp; Shift Report)
    </a>
    <div class="d-flex gap-2 flex-wrap">
        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" id="btnDownloadLab"
                data-doc-download="1"
                data-doc-selector="#lrPrintHeader, #lrMainSheetCard, #lrBottomSummaryRow"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Lab_Sheet_' . $labFileSafe . '.pdf') ?>"
                data-doc-title="<?= e('Lab Register & Cash Sheet - ' . format_date($viewDate)) ?>">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </button>
        <a href="<?= e($waLabHref) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success fw-semibold" id="btnWaLab"
                data-doc-whatsapp="1"
                data-wa-url="<?= e($waLabHref) ?>"
                data-doc-selector="#lrPrintHeader, #lrMainSheetCard, #lrBottomSummaryRow"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Lab_Sheet_' . $labFileSafe . '.pdf') ?>"
                data-share-title="<?= e('Lab Register & Cash Sheet - ' . format_date($viewDate)) ?>"
                data-share-text="<?= e($waLabMsg) ?>">
            <i class="bi bi-whatsapp me-1"></i>WhatsApp PDF
        </a>
        <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold" id="btnShareLab"
                data-doc-share="1"
                data-doc-selector="#lrPrintHeader, #lrMainSheetCard, #lrBottomSummaryRow"
                data-doc-orientation="landscape"
                data-doc-filename="<?= e('Lab_Sheet_' . $labFileSafe . '.pdf') ?>"
                data-share-title="<?= e('Lab Register & Cash Sheet - ' . format_date($viewDate)) ?>"
                data-share-text="<?= e($waLabMsg) ?>">
            <i class="bi bi-share me-1"></i>Share PDF
        </button>
        <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-dark fw-semibold">
            <i class="bi bi-printer me-1"></i>Print Lab Sheet
        </button>
    </div>
</div>

<?php if (!$isClosedShiftReadOnly): ?>
<!-- Safe Collect Due Modal (records recovery in Today's Cash/Shift without altering past date sheets!) -->
<div class="modal fade bbms-no-print" id="lrCollectDueModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="collect_lab_due">
            <input type="hidden" name="entry_id" id="cdEntryId" value="">
            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
            <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
            <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
            <div class="modal-header py-2 bg-primary text-white">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-cash-coin me-1"></i>Collect Patient Lab Due (وصولی بقایا)</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="alert alert-light border py-2 mb-2">
                    <div><strong>Patient:</strong> <span id="cdPatientName"></span> (Slip #<span id="cdSlipNo"></span>)</div>
                    <div><strong>Test:</strong> <span id="cdTestName"></span> &bull; <strong>Entry Date:</strong> <span id="cdOrigDateDisp"></span></div>
                </div>
                <div class="alert alert-info py-2 mb-3 d-none" id="cdPastDateNotice">
                    <i class="bi bi-shield-check me-1"></i>
                    <strong>Past Date / Shift Protection:</strong> Original date (<span id="cdOrigDateDisp2"></span>) cash total stays <strong>locked</strong>; this collection will be added to <strong>Today&rsquo;s (<?= e(format_date($todayStr)) ?>)</strong> cash/shift!
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label fw-semibold mb-1">Amount to Collect (PKR) *</label>
                        <input type="number" step="0.01" min="0.01" name="collect_amount" id="cdAmount" class="form-control form-control-sm fw-bold" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold mb-1">Payment Mode *</label>
                        <select name="collect_mode" id="cdMode" class="form-select form-select-sm" data-no-search="1">
                            <option value="Paid">Cash (نقد)</option>
                            <option value="Online">Online (آن لائن)</option>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-semibold mb-1">Collection Date (DD/MM/YYYY) *</label>
                        <input type="text" name="collect_date" id="cdDate" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y', strtotime($todayStr))) ?>" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary fw-semibold"><i class="bi bi-check2-circle me-1"></i>Confirm Collection</button>
            </div>
        </form>
    </div>
</div>

<!-- Safe Edit Lab Entry Modal -->
<div class="modal fade bbms-no-print" id="lrEditEntryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="edit_lab_entry">
            <input type="hidden" name="entry_id" id="eeEntryId" value="">
            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
            <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
            <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
            <div class="modal-header py-2 bg-dark text-white">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-pencil-square me-1"></i>Edit Lab Entry (ترمیم انٹری)</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="row g-2">
                    <div class="col-4 col-md-2">
                        <label class="form-label fw-semibold mb-1">Slip No *</label>
                        <input type="text" name="slip_no" id="eeSlipNo" class="form-control form-control-sm fw-bold" required>
                    </div>
                    <div class="col-8 col-md-6">
                        <label class="form-label fw-semibold mb-1">Pt Name *</label>
                        <input type="text" name="patient_name" id="eePatientName" class="form-control form-control-sm" required>
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label fw-semibold mb-1">Age / Sex</label>
                        <input type="text" name="age_sex" id="eeAgeSex" class="form-control form-control-sm" placeholder="e.g. 26 Y F">
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label fw-semibold mb-1">Test / Procedure *</label>
                        <input type="text" name="test_procedure" id="eeTestProc" class="form-control form-control-sm" required>
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label fw-semibold mb-1">Ref By</label>
                        <input type="text" name="ref_by" id="eeRefBy" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label fw-semibold mb-1">DR Name</label>
                        <input type="text" name="dr_name" id="eeDrName" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label fw-semibold mb-1">Payment Status *</label>
                        <select name="payment_status" id="eeStatus" class="form-select form-select-sm" data-no-search="1">
                            <option value="Paid">Paid (نقد)</option>
                            <option value="Due">Due (لینے ہیں)</option>
                            <option value="Online">Online (آن لائن)</option>
                            <option value="Partial">Partial (نقد + بقایا)</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label fw-semibold mb-1">Total Fee</label>
                        <input type="number" step="0.01" min="0" name="total_fee" id="eeTotalFee" class="form-control form-control-sm fw-bold">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label fw-semibold mb-1">Received Amt</label>
                        <input type="number" step="0.01" min="0" name="received_amount" id="eeReceived" class="form-control form-control-sm fw-bold text-success">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label fw-semibold mb-1">Due Amt</label>
                        <input type="number" step="0.01" min="0" name="due_amount" id="eeDue" class="form-control form-control-sm fw-bold text-primary">
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label fw-semibold mb-1">Share (Ref By)</label>
                        <div class="input-group input-group-sm">
                            <input type="number" step="0.01" min="0" name="share_amount" id="eeShare" class="form-control">
                            <select name="share_paid" id="eeSharePaid" class="form-select" data-no-search="1" style="max-width:135px;">
                                <option value="0">Unpaid (Due)</option>
                                <option value="1">Paid This Shift</option>
                                <option value="2">Settled Later</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label fw-semibold mb-1">Doctor Share</label>
                        <div class="input-group input-group-sm">
                            <input type="number" step="0.01" min="0" name="dr_share_amount" id="eeDrShare" class="form-control">
                            <select name="dr_share_paid" id="eeDrSharePaid" class="form-select" data-no-search="1" style="max-width:135px;">
                                <option value="0">Unpaid (Due)</option>
                                <option value="1">Paid This Shift</option>
                                <option value="2">Settled Later</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label fw-semibold mb-1">Note</label>
                        <input type="text" name="notes" id="eeNotes" class="form-control form-control-sm" placeholder="Optional note">
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-dark fw-semibold"><i class="bi bi-save me-1"></i>Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Safe Edit Lab Expense Modal -->
<div class="modal fade bbms-no-print" id="lrEditExpenseModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="edit_lab_expense">
            <input type="hidden" name="expense_id" id="exEditId" value="">
            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
            <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
            <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
            <div class="modal-header py-2 bg-dark text-white">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-pencil-square me-1"></i>Edit Lab Expense</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">Description *</label>
                    <input type="text" name="expense_desc" id="exEditDesc" class="form-control form-control-sm" required>
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label fw-semibold mb-1">Amount (PKR) *</label>
                        <input type="number" step="0.01" min="1" name="expense_amount" id="exEditAmt" class="form-control form-control-sm fw-bold" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold mb-1">Paid / Due</label>
                        <select name="expense_status" id="exEditStatus" class="form-select form-select-sm" data-no-search="1">
                            <option value="Paid">Paid</option>
                            <option value="Due">Due (دینے ہیں)</option>
                            <option value="Online">Online</option>
                            <option value="Settled">Settled Later</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-dark fw-semibold"><i class="bi bi-save me-1"></i>Save Expense</button>
            </div>
        </form>
    </div>
</div>

<!-- Safe Share/Expense Payment Confirmation Modal -->
<div class="modal fade bbms-no-print" id="lrConfirmActionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" id="caAction" value="">
            <input type="hidden" name="entry_id" id="caEntryId" value="">
            <input type="hidden" name="expense_id" id="caExpenseId" value="">
            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
            <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
            <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
            <div class="modal-header py-2 bg-light">
                <h6 class="modal-title fw-bold mb-0" id="caTitle">Confirm Action</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <p class="mb-2" id="caDesc"></p>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label fw-semibold mb-1">Payment Mode</label>
                        <select name="pay_mode" id="caPayMode" class="form-select form-select-sm" data-no-search="1">
                            <option value="Paid">Paid (Cash / نقد)</option>
                            <option value="Online">Online (Bank / آن لائن)</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold mb-1">Payout Date (ادائیگی کی تاریخ)</label>
                        <input type="date" name="pay_date" id="caPayDate" class="form-control form-control-sm" value="<?= e($todayStr) ?>" required>
                    </div>
                </div>
                <div class="alert alert-warning py-2 px-2 mt-2 mb-0 d-none" id="caPastDateNotice" style="font-size:0.78rem;">
                    <i class="bi bi-shield-check me-1"></i><strong>Past-Date Cash Protection:</strong> Entry date (<span id="caOrigDate"></span>) ka purana Cash aur Net (In Hand) mehfooz rahega; yeh payout <strong>aaj (<span id="caTargetDate"></span>) ke Lab Expense</strong> mein minus hoga.
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm fw-semibold" id="caSubmitBtn">Confirm</button>
            </div>
        </form>
    </div>
</div>

<!-- Safe Delete Confirmation Modal (requires explicit checkbox to prevent accidental taps) -->
<div class="modal fade bbms-no-print" id="lrConfirmDeleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content border-danger">
            <?= csrf_field() ?>
            <input type="hidden" name="action" id="delAction" value="">
            <input type="hidden" name="" id="delIdInput" value="">
            <input type="hidden" name="ret_date" value="<?= e($viewDate) ?>">
            <input type="hidden" name="ret_scope" value="<?= $useShiftScope ? 'shift' : 'day' ?>">
            <input type="hidden" name="ret_shift_id" value="<?= (int)($scopeShiftId ?? 0) ?>">
            <div class="modal-header py-2 bg-danger text-white">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-exclamation-triangle-fill me-1"></i>Confirm Safe Delete (حذف کرنے کی تصدیق)</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="alert alert-danger py-2 mb-3" id="delSummary"></div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="delConfirmChk">
                    <label class="form-check-label fw-semibold" for="delConfirmChk">
                        Yes, I want to delete this record (ہاں، میں یہ ریکارڈ حذف کرنا چاہتا ہوں)
                    </label>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-danger fw-semibold" id="delSubmitBtn" disabled><i class="bi bi-trash me-1"></i>Delete Record</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const paySel = document.getElementById("lrPayStatus");
    const totalWrap = document.getElementById("lrTotalWrap");
    const recWrap = document.getElementById("lrRecWrap");
    const dueWrap = document.getElementById("lrDueWrap");
    const totalIn = document.getElementById("lrTotalFee");
    const recIn = document.getElementById("lrRecAmt");
    const dueIn = document.getElementById("lrDueAmt");
    if (paySel && recWrap && dueWrap) {
        function syncPay() {
            const v = paySel.value;
            if (v === "Paid" || v === "Online") {
                if (totalWrap) totalWrap.classList.add("d-none");
                recWrap.classList.remove("d-none");
                dueWrap.classList.add("d-none");
                if (totalIn) { totalIn.required = false; totalIn.value = ""; }
                if (recIn) recIn.required = true;
                if (dueIn) { dueIn.required = false; dueIn.value = ""; }
            } else if (v === "Due") {
                if (totalWrap) totalWrap.classList.add("d-none");
                recWrap.classList.add("d-none");
                dueWrap.classList.remove("d-none");
                if (totalIn) { totalIn.required = false; totalIn.value = ""; }
                if (recIn) { recIn.required = false; recIn.value = "0"; }
                if (dueIn) dueIn.required = true;
            } else {
                if (totalWrap) totalWrap.classList.remove("d-none");
                recWrap.classList.remove("d-none");
                dueWrap.classList.remove("d-none");
                if (totalIn) totalIn.required = true;
                if (recIn) recIn.required = true;
                if (dueIn) dueIn.required = true;
                const tVal = parseFloat(totalIn ? totalIn.value : "") || 0;
                const rVal = parseFloat(recIn ? recIn.value : "") || 0;
                const dVal = parseFloat(dueIn ? dueIn.value : "") || 0;
                if (tVal <= 0 && (rVal > 0 || dVal > 0) && totalIn) {
                    totalIn.value = (rVal + dVal).toFixed(2).replace(/\.00$/, "");
                }
            }
        }
        function recalcFromTotalOrRec() {
            if (paySel.value !== "Partial" || !totalIn || !recIn || !dueIn) return;
            const tot = parseFloat(totalIn.value);
            const rec = parseFloat(recIn.value);
            if (!isNaN(tot) && tot >= 0) {
                const r = isNaN(rec) ? 0 : rec;
                const rem = Math.max(0, tot - r);
                dueIn.value = (Math.round(rem * 100) / 100).toString();
            }
        }
        function recalcFromDue() {
            if (paySel.value !== "Partial" || !totalIn || !recIn || !dueIn) return;
            const rec = parseFloat(recIn.value);
            const due = parseFloat(dueIn.value);
            const r = isNaN(rec) ? 0 : rec;
            const d = isNaN(due) ? 0 : due;
            totalIn.value = (Math.round((r + d) * 100) / 100).toString();
        }
        if (totalIn) totalIn.addEventListener("input", recalcFromTotalOrRec);
        if (recIn) recIn.addEventListener("input", recalcFromTotalOrRec);
        if (dueIn) dueIn.addEventListener("input", recalcFromDue);
        paySel.addEventListener("change", syncPay);
        syncPay();
    }

    // Safe Collect Due Modal wiring
    const collectModalEl = document.getElementById("lrCollectDueModal");
    if (collectModalEl && window.bootstrap) {
        const collectModal = new bootstrap.Modal(collectModalEl);
        const todayIso = "' . e($todayStr) . '";
        document.querySelectorAll(".lr-btn-collect").forEach(function(btn){
            btn.addEventListener("click", function(){
                document.getElementById("cdEntryId").value = btn.getAttribute("data-id") || "";
                document.getElementById("cdSlipNo").textContent = btn.getAttribute("data-slip") || "";
                document.getElementById("cdPatientName").textContent = btn.getAttribute("data-patient") || "";
                document.getElementById("cdTestName").textContent = btn.getAttribute("data-test") || "";
                const origIso = btn.getAttribute("data-entry-date") || "";
                const origDisp = btn.getAttribute("data-entry-date-disp") || origIso;
                document.getElementById("cdOrigDateDisp").textContent = origDisp;
                document.getElementById("cdOrigDateDisp2").textContent = origDisp;
                document.getElementById("cdAmount").value = btn.getAttribute("data-due") || "0";
                const pastNotice = document.getElementById("cdPastDateNotice");
                if (pastNotice) pastNotice.classList.toggle("d-none", origIso === todayIso);
                collectModal.show();
            });
        });
    }

    // Safe Edit Lab Entry Modal wiring
    const editEntryEl = document.getElementById("lrEditEntryModal");
    if (editEntryEl && window.bootstrap) {
        const editEntryModal = new bootstrap.Modal(editEntryEl);
        const eeSt = document.getElementById("eeStatus");
        const eeTot = document.getElementById("eeTotalFee");
        const eeRec = document.getElementById("eeReceived");
        const eeDue = document.getElementById("eeDue");
        function syncEditFields() {
            const st = eeSt.value;
            if (st === "Paid" || st === "Online") {
                eeDue.value = "0.00";
                eeDue.readOnly = true;
                eeRec.readOnly = false;
                eeTot.value = eeRec.value;
            } else if (st === "Due") {
                eeRec.value = "0.00";
                eeRec.readOnly = true;
                eeDue.readOnly = false;
                eeTot.value = eeDue.value;
            } else {
                eeRec.readOnly = false;
                eeDue.readOnly = false;
            }
        }
        eeSt.addEventListener("change", syncEditFields);
        eeRec.addEventListener("input", function(){
            if (eeSt.value === "Partial") {
                const t = parseFloat(eeTot.value) || 0;
                const r = parseFloat(eeRec.value) || 0;
                if (t >= r) eeDue.value = (t - r).toFixed(2);
            } else if (eeSt.value === "Paid" || eeSt.value === "Online") {
                eeTot.value = eeRec.value;
            }
        });
        eeTot.addEventListener("input", function(){
            if (eeSt.value === "Partial") {
                const t = parseFloat(eeTot.value) || 0;
                const r = parseFloat(eeRec.value) || 0;
                eeDue.value = Math.max(0, t - r).toFixed(2);
            } else if (eeSt.value === "Due") {
                eeDue.value = eeTot.value;
            } else {
                eeRec.value = eeTot.value;
            }
        });
        eeDue.addEventListener("input", function(){
            if (eeSt.value === "Partial") {
                const r = parseFloat(eeRec.value) || 0;
                const d = parseFloat(eeDue.value) || 0;
                eeTot.value = (r + d).toFixed(2);
            } else if (eeSt.value === "Due") {
                eeTot.value = eeDue.value;
            }
        });

        document.querySelectorAll(".lr-btn-edit-entry").forEach(function(btn){
            btn.addEventListener("click", function(){
                document.getElementById("eeEntryId").value = btn.getAttribute("data-id") || "";
                document.getElementById("eeSlipNo").value = btn.getAttribute("data-slip") || "";
                document.getElementById("eePatientName").value = btn.getAttribute("data-patient") || "";
                document.getElementById("eeAgeSex").value = btn.getAttribute("data-agesex") || "";
                document.getElementById("eeTestProc").value = btn.getAttribute("data-test") || "";
                document.getElementById("eeRefBy").value = btn.getAttribute("data-refby") || "";
                document.getElementById("eeDrName").value = btn.getAttribute("data-drname") || "";
                eeSt.value = btn.getAttribute("data-status") || "Paid";
                eeTot.value = btn.getAttribute("data-total") || "0.00";
                eeRec.value = btn.getAttribute("data-received") || "0.00";
                eeDue.value = btn.getAttribute("data-due") || "0.00";
                document.getElementById("eeShare").value = btn.getAttribute("data-share") || "0.00";
                document.getElementById("eeSharePaid").value = btn.getAttribute("data-share-paid") || "0";
                document.getElementById("eeDrShare").value = btn.getAttribute("data-drshare") || "0.00";
                document.getElementById("eeDrSharePaid").value = btn.getAttribute("data-drshare-paid") || "0";
                document.getElementById("eeNotes").value = btn.getAttribute("data-notes") || "";
                syncEditFields();
                editEntryModal.show();
            });
        });
    }

    // Safe Edit Expense Modal wiring
    const editExpEl = document.getElementById("lrEditExpenseModal");
    if (editExpEl && window.bootstrap) {
        const editExpModal = new bootstrap.Modal(editExpEl);
        document.querySelectorAll(".lr-btn-edit-expense").forEach(function(btn){
            btn.addEventListener("click", function(){
                document.getElementById("exEditId").value = btn.getAttribute("data-id") || "";
                document.getElementById("exEditDesc").value = btn.getAttribute("data-desc") || "";
                document.getElementById("exEditAmt").value = btn.getAttribute("data-amount") || "0";
                document.getElementById("exEditStatus").value = btn.getAttribute("data-status") || "Paid";
                editExpModal.show();
            });
        });
    }

    // Safe Share/Expense Confirm Modal wiring
    const caEl = document.getElementById("lrConfirmActionModal");
    if (caEl && window.bootstrap) {
        const caModal = new bootstrap.Modal(caEl);
        const caPayDate = document.getElementById("caPayDate");
        const caPayMode = document.getElementById("caPayMode");
        const caNotice = document.getElementById("caPastDateNotice");
        let caOrigYmd = "";
        let caOrigDisp = "";
        function refreshCaNotice() {
            const targetYmd = caPayDate ? caPayDate.value : "";
            const isOnline = caPayMode && caPayMode.value === "Online";
            if (caNotice && caOrigYmd && (caOrigYmd !== targetYmd || isOnline)) {
                document.getElementById("caOrigDate").textContent = caOrigDisp || caOrigYmd;
                document.getElementById("caTargetDate").textContent = targetYmd || "today";
                caNotice.classList.remove("d-none");
            } else if (caNotice) {
                caNotice.classList.add("d-none");
            }
        }
        if (caPayDate) caPayDate.addEventListener("change", refreshCaNotice);
        if (caPayMode) caPayMode.addEventListener("change", refreshCaNotice);
        document.querySelectorAll(".lr-btn-confirm-action").forEach(function(btn){
            btn.addEventListener("click", function(){
                document.getElementById("caAction").value = btn.getAttribute("data-action") || "";
                document.getElementById("caEntryId").value = btn.getAttribute("data-entry-id") || "";
                document.getElementById("caExpenseId").value = btn.getAttribute("data-expense-id") || "";
                document.getElementById("caTitle").textContent = btn.getAttribute("data-title") || "Confirm";
                document.getElementById("caDesc").textContent = btn.getAttribute("data-desc") || "";
                caOrigYmd = btn.getAttribute("data-entry-date") || "";
                caOrigDisp = btn.getAttribute("data-entry-date-disp") || caOrigYmd;
                if (caPayMode) caPayMode.value = "Paid";
                if (caPayDate) caPayDate.value = "' . e($todayStr) . '";
                refreshCaNotice();
                const subBtn = document.getElementById("caSubmitBtn");
                subBtn.textContent = btn.getAttribute("data-btn-label") || "Confirm";
                subBtn.className = "btn btn-sm fw-semibold " + (btn.getAttribute("data-btn-class") || "btn-primary");
                caModal.show();
            });
        });
    }

    // Safe Delete Modal wiring (checkbox-gated)
    const delEl = document.getElementById("lrConfirmDeleteModal");
    if (delEl && window.bootstrap) {
        const delModal = new bootstrap.Modal(delEl);
        const delChk = document.getElementById("delConfirmChk");
        const delSub = document.getElementById("delSubmitBtn");
        delChk.addEventListener("change", function(){
            delSub.disabled = !delChk.checked;
        });
        document.querySelectorAll(".lr-btn-delete").forEach(function(btn){
            btn.addEventListener("click", function(){
                document.getElementById("delAction").value = btn.getAttribute("data-action") || "";
                const idInp = document.getElementById("delIdInput");
                idInp.name = btn.getAttribute("data-id-name") || "entry_id";
                idInp.value = btn.getAttribute("data-id-val") || "";
                document.getElementById("delSummary").textContent = btn.getAttribute("data-summary") || "";
                delChk.checked = false;
                delSub.disabled = true;
                delModal.show();
            });
        });
    }
    // Consumable Items toggle inside Lab Register
    const lrConsBtn = document.getElementById("lrToggleConsBtn");
    const lrConsBody = document.getElementById("lrConsumablesBody");
    if (lrConsBtn && lrConsBody) {
        lrConsBtn.addEventListener("click", function(){
            const isHidden = lrConsBody.classList.toggle("d-none");
            lrConsBtn.setAttribute("aria-expanded", isHidden ? "false" : "true");
            lrConsBtn.innerHTML = isHidden
                ? "<i class=\"bi bi-chevron-down me-1\"></i>Show Items"
                : "<i class=\"bi bi-chevron-up me-1\"></i>Hide Items";
        });
    }
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
