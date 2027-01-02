<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('dashboard.view');

// Auto-mark expired active inventory units transactionally so expired stock is never shown as Available
$expiredRows = db_fetch_all(
    "SELECT id, unit_code, inventory_status, storage_location_id
     FROM blood_units
     WHERE is_deleted = 0 AND expiry_date < CURDATE()
       AND inventory_status IN ('Available','Reserved','Quarantine','Testing Pending','Processing')"
);
if (!empty($expiredRows)) {
    db_begin();
    try {
        foreach ($expiredRows as $er) {
            db_exec("UPDATE blood_units SET inventory_status = 'Expired', is_reserved = 0, reserved_for_request_id = NULL WHERE id = ?", [(int)$er['id']], 'i');
            record_inventory_movement([
                'blood_unit_id' => (int)$er['id'],
                'from_status' => $er['inventory_status'],
                'to_status' => 'Expired',
                'from_location_id' => $er['storage_location_id'],
                'to_location_id' => $er['storage_location_id'],
                'transaction_type' => 'Expiry',
                'quantity' => 1,
                'reference_type' => 'system_expiry',
                'reference_code' => $er['unit_code'],
                'reason' => 'Unit passed expiry date',
            ]);
        }
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        error_log('[BBMS Auto Expiry] ' . $e->getMessage());
    }
}

$openShiftNow = bbms_get_open_shift();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $postAction = (string)($_POST['action'] ?? '');
    $pDate = bbms_parse_date((string)($_POST['progress_date'] ?? ''), date('Y-m-d')) ?: date('Y-m-d');
    $pScope = (($_POST['prog_scope'] ?? '') === 'shift') ? 'shift' : 'day';
    $dashBack = ($pScope === 'shift')
        ? 'pages/dashboard.php?prog_scope=shift'
        : ('pages/dashboard.php?progress_date=' . urlencode($pDate) . '&prog_scope=day');

    if ($postAction === 'cancel_return_issue') {
        require_any_perm(['issues.issue', 'returns.create', 'inventory.create', 'finance.create']);
        try {
            $res = bbms_cancel_or_return_issue((int)($_POST['issue_id'] ?? 0), 'Returned / Cancelled from Dashboard', (int)current_user()['id']);
            set_flash('success', bbms_format_return_issue_flash($res));
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect($dashBack);
    } elseif ($postAction === 'mark_issue_share_paid') {
        require_any_perm(['issues.issue', 'finance.create', 'dashboard.view']);
        try {
            $res = bbms_mark_issue_share_paid((int)($_POST['issue_id'] ?? 0), (int)current_user()['id']);
            set_flash('success', "Share (" . format_money($res['share_amount']) . ") marked Paid in Cash for {$res['issue_code']}.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect($dashBack);
    } elseif ($postAction === 'reverse_consumable_movement') {
        require_any_perm(['inventory.create', 'inventory.view', 'dashboard.view']);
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
                audit_log('CONSUMABLE_MOVEMENT_REVERSED', 'inventory', $cid, (string)($ci['item_name'] ?? 'Consumable'), ['qty_change' => $delta], ['reversed_movement_id' => $movId]);
                db_commit();
                set_flash('success', 'Consumable entry reversed & deleted; stock quantity restored.');
            } catch (Throwable $e) {
                db_rollback();
                set_flash('danger', $e->getMessage());
            }
        }
        redirect($dashBack);
    } elseif ($postAction === 'add_daily_expense') {
        require_any_perm(['reports.view', 'finance.create', 'issues.view']);
        try {
            $desc = trim((string)($_POST['expense_desc'] ?? ''));
            $amt = round((float)($_POST['expense_amount'] ?? 0), 2);
            if ($desc === '') {
                throw new RuntimeException('Please enter expense description (e.g. Ballpoints, Chair repair).');
            }
            if ($amt <= 0) {
                throw new RuntimeException('Please enter an expense amount greater than 0.');
            }
            $uid = (int)current_user()['id'];
            $expCode = next_document_number('expense');
            $expId = db_insert(
                "INSERT INTO expenses (expense_code, expense_date, category, amount, payment_method, vendor_name, description, created_by, approved_by, approved_at, status)
                 VALUES (?, ?, 'Daily Expense', ?, 'Cash', 'Counter Daily Expense', ?, ?, ?, NOW(), 'Approved')",
                [$expCode, $pDate, $amt, $desc, $uid, $uid]
            );
            audit_log('DAILY_SHIFT_EXPENSE_ADDED', 'reports', $expId, $expCode, null, ['amount' => $amt, 'desc' => $desc, 'shift_id' => $openShiftNow ? (int)$openShiftNow['id'] : null]);
            set_flash('success', "Daily Expense added ({$desc}: " . format_money($amt) . ") and deducted from Cash.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect($dashBack);
    } elseif ($postAction === 'void_daily_expense') {
        require_any_perm(['reports.view', 'finance.create', 'issues.view']);
        try {
            $uid = (int)current_user()['id'];
            $expId = (int)($_POST['expense_id'] ?? 0);
            $expRow = db_fetch_one("SELECT * FROM expenses WHERE id = ? AND category = 'Daily Expense' AND is_deleted = 0", [$expId], 'i');
            if (!$expRow) {
                throw new RuntimeException('Daily expense entry not found.');
            }
            if ($openShiftNow) {
                bbms_assert_shift_mutable((int)$openShiftNow['id'], (string)($expRow['created_at'] ?? ''));
            }
            db_exec(
                "UPDATE expenses SET status = 'Voided', is_deleted = 1, deleted_at = NOW(), deleted_by = ? WHERE id = ?",
                [$uid, $expId],
                'ii'
            );
            audit_log('DAILY_SHIFT_EXPENSE_VOIDED', 'reports', $expId, (string)$expRow['expense_code']);
            set_flash('info', "Removed Daily Expense {$expRow['expense_code']} (" . format_money($expRow['amount']) . ").");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect($dashBack);
    } elseif ($postAction === 'record_owner_cash_dash') {
        require_any_perm(['finance.create', 'reports.view', 'dashboard.view']);
        try {
            $recAmt = (float)($_POST['amount'] ?? 0);
            $recMode = trim((string)($_POST['payment_method'] ?? 'Cash'));
            $recDate = bbms_parse_date((string)($_POST['handover_date'] ?? ''), $pDate) ?: $pDate;
            $recNote = trim((string)($_POST['notes'] ?? ''));
            $recShiftId = ($pScope === 'shift' && $openShiftNow) ? (int)$openShiftNow['id'] : null;
            $recRow = bbms_record_owner_cash_handover(
                $recAmt,
                'Doctor Sahib (Owner)',
                $recMode,
                $recNote,
                (int)current_user()['id'],
                $recShiftId,
                (string)(current_user()['full_name'] ?? ''),
                $recDate
            );
            set_flash('success', "Owner Receiving saved: " . format_money($recRow['amount']) . " ({$recMode}) for " . format_date($recDate) . " [{$recRow['handover_code']}].");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect($dashBack);
    } elseif ($postAction === 'cancel_stock_in_purchase') {
        require_any_perm(['inventory.create', 'inventory.edit', 'finance.create', 'reports.view']);
        try {
            $uid = (int)current_user()['id'];
            $rawIds = array_filter(array_map('intval', explode(',', (string)($_POST['unit_ids'] ?? ''))), fn($x) => $x > 0);
            $unitIds = array_values(array_unique($rawIds));
            $expId = (int)($_POST['expense_id'] ?? 0);
            if (empty($unitIds)) {
                throw new RuntimeException('No stock bags found to cancel.');
            }
            db_begin();
            try {
                $ph = implode(',', array_fill(0, count($unitIds), '?'));
                $units = db_fetch_all(
                    "SELECT id, barcode, inventory_status, created_at FROM blood_units WHERE id IN ({$ph}) AND is_deleted = 0 FOR UPDATE",
                    $unitIds
                );
                if (count($units) !== count($unitIds)) {
                    throw new RuntimeException('Some bags in this entry were already removed or not found.');
                }
                foreach ($units as $u) {
                    if ($openShiftNow) {
                        bbms_assert_shift_mutable((int)$openShiftNow['id'], (string)($u['created_at'] ?? ''));
                    }
                    if (!in_array((string)$u['inventory_status'], ['Available', 'Pending Verification'], true)) {
                        throw new RuntimeException("Cannot cancel: bag {$u['barcode']} is already '{$u['inventory_status']}'.");
                    }
                }
                db_exec(
                    "UPDATE blood_units SET is_deleted = 1, inventory_status = 'Discarded', notes = CONCAT(COALESCE(notes,''), ?) WHERE id IN ({$ph})",
                    array_merge([' [Cancelled Stock In by ' . (current_user()['full_name'] ?? 'Staff') . ']'], $unitIds)
                );
                if ($expId > 0) {
                    $expRow = db_fetch_one("SELECT id, expense_code FROM expenses WHERE id = ? AND is_deleted = 0 FOR UPDATE", [$expId], 'i');
                    if ($expRow) {
                        db_exec(
                            "UPDATE expenses SET status = 'Voided', is_deleted = 1, deleted_at = NOW(), deleted_by = ? WHERE id = ?",
                            [$uid, $expId],
                            'ii'
                        );
                    }
                }
                audit_log('STOCK_IN_PURCHASE_CANCELLED', 'inventory', $expId ?: $unitIds[0], count($unitIds) . ' Bag(s)', ['unit_ids' => $unitIds, 'expense_id' => $expId], ['cancelled' => true]);
                db_commit();
                set_flash('success', 'Cancelled Stock In entry (' . count($unitIds) . ' bag(s)) — removed from Stock and Party Khata.');
            } catch (Throwable $e) {
                db_rollback();
                throw $e;
            }
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect($dashBack);
    } elseif ($postAction === 'start_shift') {
        require_any_perm(['reports.view', 'inventory.view', 'issues.view']);
        try {
            $uid = (int)current_user()['id'];
            $staffUser = db_fetch_one("SELECT id, full_name, username, status FROM users WHERE id = ? AND is_deleted = 0 LIMIT 1", [$uid], 'i');
            if (!$staffUser || $staffUser['status'] !== 'active') {
                throw new RuntimeException('Your user account is not active.');
            }
            $openingCash = max(0.0, (float)($_POST['opening_cash'] ?? 0));
            $notes = trim((string)($_POST['shift_notes'] ?? ''));
            $shiftId = bbms_start_daily_shift((int)$staffUser['id'], (string)$staffUser['full_name'], $openingCash, $notes, '');
            set_flash('success', "Shift started for {$staffUser['full_name']} (" . date('h:i A') . ") at Opening Cash " . format_money($openingCash) . ".");
            redirect('pages/dashboard.php?prog_scope=shift');
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect($dashBack);
        }
    } elseif ($postAction === 'close_shift') {
        require_any_perm(['reports.view', 'inventory.view', 'issues.view']);
        try {
            $uid = (int)current_user()['id'];
            $shiftId = (int)($_POST['shift_id'] ?? 0);
            $handoverTo = trim((string)($_POST['handover_to'] ?? ''));
            $notes = trim((string)($_POST['handover_notes'] ?? ''));
            if ($handoverTo === '') {
                throw new RuntimeException('Please select the next employee to hand over this shift to.');
            }
            $closed = bbms_close_daily_shift($shiftId, $uid, $handoverTo, $notes);
            logout_user();
            session_start();
            set_flash(
                'success',
                "Shift {$closed['shift_code']} closed & handed over to {$handoverTo} (Closing Cash: " . format_money($closed['closing_cash']) . ")."
            );
            redirect('login.php');
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect($dashBack);
        }
    }
}

$simpleMode = is_simple_mode();
$expUrgentDays = (int)setting('expiry_alert_days_urgent', 7);
$expPrimaryDays = (int)setting('expiry_alert_days_primary', 30);

// Inventory summary KPIs
$invSummary = db_fetch_one(
    "SELECT
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS total_available,
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bc.code = 'WB' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS wb_units,
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bc.code = 'PRBC' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS prbc_units,
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bc.code = 'PLT' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS plt_units,
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bc.code IN ('FFP','PLS') AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS plasma_units,
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bc.code = 'CRYO' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS cryo_units,
        SUM(CASE WHEN bu.inventory_status = 'Reserved' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS reserved_units,
        SUM(CASE WHEN bu.inventory_status IN ('Quarantine','Testing Pending','Returned Pending Inspection') THEN 1 ELSE 0 END) AS quarantined_units,
        SUM(CASE WHEN bu.inventory_status = 'Expired' THEN 1 ELSE 0 END) AS expired_units,
        SUM(CASE WHEN bu.inventory_status IN ('Available','Reserved') AND bu.expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY) THEN 1 ELSE 0 END) AS exp_7_days,
        SUM(CASE WHEN bu.inventory_status IN ('Available','Reserved') AND bu.expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY) THEN 1 ELSE 0 END) AS exp_30_days
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0",
    [$expUrgentDays, $expPrimaryDays],
    'ii'
) ?: [];

$bgLookups = get_lookups('blood_group');
$bgCountsRaw = db_fetch_all(
    "SELECT COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) AS bg,
        SUM(CASE WHEN bu.inventory_status = 'Available' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS available_qty,
        SUM(CASE WHEN bu.inventory_status = 'Reserved' AND bu.expiry_date >= CURDATE() THEN 1 ELSE 0 END) AS reserved_qty,
        SUM(CASE WHEN bu.inventory_status IN ('Available','Reserved') AND bu.expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY) THEN 1 ELSE 0 END) AS expiring_soon
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0
       AND bc.code != 'FFP'
       AND COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) != 'FFP'
     GROUP BY COALESCE(bu.confirmed_blood_group, bu.initial_blood_group)",
    [$expUrgentDays],
    'i'
);
$bgMap = [];
foreach ($bgCountsRaw as $r) {
    $bgMap[$r['bg']] = $r;
}
$ffpCompId = (int)(db_fetch_val("SELECT id FROM blood_components WHERE code = 'FFP' AND is_deleted = 0 LIMIT 1") ?: 0);
$ffpAvailableCount = (int)db_fetch_val(
    "SELECT COUNT(*) FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0 AND bu.inventory_status = 'Available' AND bu.expiry_date >= CURDATE()
       AND (bc.code = 'FFP' OR COALESCE(bu.confirmed_blood_group, bu.initial_blood_group) = 'FFP')"
);
$posBgLookups = array_values(array_filter($bgLookups, fn($x) => !str_ends_with($x['item_code'], '-')));
$negBgLookups = array_values(array_filter($bgLookups, fn($x) => str_ends_with($x['item_code'], '-')));

$donorStats = db_fetch_one(
    "SELECT COUNT(*) AS total_donors, SUM(CASE WHEN status = 'Active' THEN 1 ELSE 0 END) AS active_donors, SUM(CASE WHEN status IN ('Deferred','Permanently Deferred') THEN 1 ELSE 0 END) AS deferred_donors FROM donors WHERE is_deleted = 0"
) ?: [];

$donStats = db_fetch_one(
    "SELECT SUM(CASE WHEN donation_date = CURDATE() AND status = 'Collected' THEN 1 ELSE 0 END) AS donations_today, SUM(CASE WHEN YEAR(donation_date) = YEAR(CURDATE()) AND MONTH(donation_date) = MONTH(CURDATE()) AND status = 'Collected' THEN 1 ELSE 0 END) AS donations_month FROM donations WHERE is_deleted = 0"
) ?: [];

$reqStats = db_fetch_one(
    "SELECT SUM(CASE WHEN DATE(request_datetime) = CURDATE() THEN 1 ELSE 0 END) AS requests_today, SUM(CASE WHEN status IN ('Submitted','Pending Approval','Approved','Partially Fulfilled') THEN 1 ELSE 0 END) AS pending_requests, SUM(CASE WHEN priority = 'Emergency' AND status IN ('Submitted','Pending Approval','Approved','Partially Fulfilled') THEN 1 ELSE 0 END) AS emergency_requests FROM blood_requests WHERE is_deleted = 0"
) ?: [];

$issueStats = db_fetch_one(
    "SELECT SUM(CASE WHEN DATE(bi.issue_datetime) = CURDATE() THEN bii.quantity ELSE 0 END) AS issued_today, SUM(CASE WHEN YEAR(bi.issue_datetime) = YEAR(CURDATE()) AND MONTH(bi.issue_datetime) = MONTH(CURDATE()) THEN bii.quantity ELSE 0 END) AS issued_month FROM blood_issue_items bii INNER JOIN blood_issues bi ON bi.id = bii.issue_id WHERE bi.status != 'Voided' AND COALESCE(bi.transport_details, '') != 'Direct Replacement Bleed'"
) ?: [];

$wastageTotal = (int)db_fetch_val("SELECT COUNT(*) FROM blood_units WHERE is_deleted = 0 AND inventory_status IN ('Discarded','Expired')");
$discardedTotalCount = (int)db_fetch_val("SELECT COUNT(*) FROM blood_units WHERE is_deleted = 0 AND (inventory_status IN ('Discarded', 'Expired') OR (inventory_status IN ('Available', 'Reserved') AND expiry_date < CURDATE()))");
$discardedTodayCount = (int)db_fetch_val("SELECT COUNT(*) FROM inventory_movements WHERE to_status = 'Discarded' AND DATE(transaction_at) = CURDATE()")
    + (int)db_fetch_val("SELECT COUNT(*) FROM blood_units WHERE is_deleted = 0 AND inventory_status IN ('Available', 'Reserved', 'Expired') AND expiry_date = DATE_SUB(CURDATE(), INTERVAL 1 DAY)");
$wbAvailableCount = max(0, (int)($invSummary['total_available'] ?? 0) - $ffpAvailableCount);
$openTempAlerts = (int)db_fetch_val("SELECT COUNT(*) FROM temperature_alerts WHERE status != 'Resolved'");
$pendingStockCount = bbms_get_pending_stock_count();
$consumableItems = $simpleMode ? bbms_get_consumables() : [];
$progressDate = $simpleMode ? (bbms_parse_date((string)($_GET['progress_date'] ?? ''), date('Y-m-d')) ?: date('Y-m-d')) : date('Y-m-d');
$lastClosedShift = ($simpleMode) ? db_fetch_one("SELECT * FROM daily_shift_handovers WHERE status = 'Closed' ORDER BY id DESC LIMIT 1") : null;
$reqProgScope = (string)($_GET['prog_scope'] ?? '');
if ($simpleMode && $reqProgScope === 'last_shift' && $lastClosedShift) {
    $progScope = 'last_shift';
    $progressDate = (string)$lastClosedShift['shift_date'];
    $dailyProgress = bbms_get_daily_working_summary($progressDate, null, (string)$lastClosedShift['started_at'], (string)$lastClosedShift['ended_at'], (float)$lastClosedShift['opening_cash']);
    $progLabSummary = has_perm('laboratory.view') ? bbms_lab_get_summary($progressDate, (string)$lastClosedShift['started_at'], (string)$lastClosedShift['ended_at'], (int)$lastClosedShift['id']) : ['totals' => []];
} elseif ($simpleMode && $openShiftNow && ($reqProgScope === 'shift' || ($reqProgScope !== 'day' && !isset($_GET['progress_date'])))) {
    $progScope = 'shift';
    $progressDate = (string)$openShiftNow['shift_date'];
    $dailyProgress = bbms_get_daily_working_summary($progressDate, null, (string)$openShiftNow['started_at'], null, (float)$openShiftNow['opening_cash']);
    $progLabSummary = has_perm('laboratory.view') ? bbms_lab_get_summary($progressDate, (string)$openShiftNow['started_at'], null, (int)$openShiftNow['id']) : ['totals' => []];
} else {
    $progScope = 'day';
    $dailyProgress = $simpleMode ? bbms_get_daily_working_summary($progressDate) : [];
    $progLabSummary = ($simpleMode && has_perm('laboratory.view')) ? bbms_lab_get_summary($progressDate) : ['totals' => []];
}
$todayProgress = $simpleMode ? (($progressDate === date('Y-m-d') && $progScope === 'day') ? $dailyProgress : bbms_get_daily_working_summary(date('Y-m-d'))) : [];
$todayTotals = $todayProgress['totals'] ?? [];
$progTotals = $dailyProgress['totals'] ?? [];
$progLabTotals = $progLabSummary['totals'] ?? [];

$isLabOnlyUser = has_perm('laboratory.view') && !has_any_perm(['inventory.view', 'issues.view', 'requests.view', 'donations.create', 'reports.view']);
$labTodaySummary = $isLabOnlyUser ? (bbms_lab_get_summary(date('Y-m-d'))['totals'] ?? []) : [];

$page_title = $isLabOnlyUser
    ? ('Laboratory Workspace — ' . setting('blood_bank_short_name', 'PRBC Blood Bank'))
    : ($simpleMode ? 'Welcome to ' . setting('blood_bank_short_name', 'Blood Bank') : 'Operational Dashboard');
$page_subtitle = $isLabOnlyUser
    ? 'لیب رجسٹر اور ٹیسٹ انٹری — Daily Lab Sheet, Cash / Online Summary & Lab History'
    : ($simpleMode ? 'آسان بلڈ بینک سسٹم — Quick blood availability, donor help, and requests' : 'Real-time blood unit traceability, stock thresholds, and clinical demand');
$breadcrumbs = [['label' => $simpleMode ? 'Home' : 'Dashboard']];
$page_actions = '<button type="button" id="btnRefreshDashStock" class="btn btn-sm btn-outline-success fw-semibold" onclick="window.location.reload()"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
include __DIR__ . '/../includes/layout_start.php';
?>

<?php if ($openTempAlerts > 0): ?>
<div class="alert alert-danger d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
    <div><i class="bi bi-thermometer-high me-2"></i><strong>Cold Chain Alert:</strong> <?= $openTempAlerts ?> unresolved temperature alert(s).</div>
    <?php if (has_perm('cold_chain.view')): ?><a href="<?= e(url('pages/storage_locations.php')) ?>" class="btn btn-sm btn-danger">Check Cold Chain</a><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($isLabOnlyUser): ?>
<!-- LAB-ONLY OPERATOR WORKSPACE HOME (e.g. Sneha — Zero Blood Bank exposure) -->
<div class="row g-3 mb-3">
    <div class="col-md-6">
        <a href="<?= e(url('pages/lab_register.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-primary text-center p-4 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-primary-subtle text-primary mb-2" style="width:54px;height:54px;">
                    <i class="bi bi-clipboard2-pulse fs-3"></i>
                </div>
                <div class="fw-bold text-dark fs-5">Lab Sheet (لیب رجسٹر)</div>
                <div class="small text-muted mt-1">Add Today's Lab Tests, Paid/Due/Online &amp; Lab Expenses</div>
                <div class="mt-2"><span class="badge bg-primary"><?= (int)($labTodaySummary['entry_count'] ?? 0) ?> Entries Today</span></div>
            </div>
        </a>
    </div>
    <div class="col-md-6">
        <a href="<?= e(url('pages/lab_history.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-secondary-subtle text-center p-4 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-light text-dark border mb-2" style="width:54px;height:54px;">
                    <i class="bi bi-clock-history fs-3"></i>
                </div>
                <div class="fw-bold text-dark fs-5">Lab History &amp; Search</div>
                <div class="small text-muted mt-1">Search past lab slips by date, patient name, slip # or Paid/Due status</div>
            </div>
        </a>
    </div>
</div>
<div class="bbms-card p-3">
    <div class="fw-bold small mb-2"><i class="bi bi-cash-coin text-success me-1"></i>Today's Lab Summary (<?= e(format_date(date('Y-m-d'))) ?>)</div>
    <div class="row g-2 text-center small">
        <div class="col-6 col-md-3">
            <div class="border rounded p-2 bg-success-subtle bg-opacity-25">
                <div class="text-success" style="font-size:0.75rem;">Cash Received</div>
                <div class="fw-bold fs-6 text-success"><?= format_money($labTodaySummary['cash_received'] ?? 0) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="border rounded p-2 bg-info-subtle bg-opacity-25">
                <div class="text-info-emphasis" style="font-size:0.75rem;">Online Received</div>
                <div class="fw-bold fs-6 text-info-emphasis"><?= format_money($labTodaySummary['online_received'] ?? 0) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="border rounded p-2 bg-primary-subtle bg-opacity-25">
                <div class="text-primary" style="font-size:0.75rem;">Receivable Due (لینے ہیں)</div>
                <div class="fw-bold fs-6 text-primary"><?= format_money($labTodaySummary['total_lenay_hain'] ?? 0) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="border rounded p-2 bg-light border-success">
                <div class="text-success fw-semibold" style="font-size:0.75rem;">Final Lab Cash in Hand</div>
                <div class="fw-bold fs-6 text-dark"><?= format_money($labTodaySummary['final_amount'] ?? 0) ?></div>
            </div>
        </div>
    </div>
</div>
<?php elseif ($simpleMode): ?>
<!-- SIMPLE, EASY STRAIGHTFORWARD HOME SCREEN (Exact Client Layout Order) -->

<!-- ROW 1: Patient Issue & Report | Stock In | Stock Out (3 per row) -->
<div class="row g-2 mb-2">
    <?php if (has_perm('issues.view')): ?>
    <div class="col-6 col-md-4">
        <a href="<?= e(url('pages/quick_issue.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-danger-subtle text-center p-2 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger-subtle text-danger mb-1" style="width:38px;height:38px;"><i class="bi bi-file-earmark-medical fs-5"></i></div>
                <div class="fw-bold text-dark small lh-sm">Patient Issue &amp; Report</div>
                <div class="text-muted" style="font-size:0.72rem;">مریض + کراس میچ رپورٹ</div>
            </div>
        </a>
    </div>
    <?php endif; ?>
    <?php if (has_perm('inventory.create')): ?>
    <div class="col-6 col-md-4">
        <a href="<?= e(url('pages/stock_purchase.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-primary-subtle text-center p-2 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-primary-subtle text-primary mb-1" style="width:38px;height:38px;"><i class="bi bi-bag-plus fs-5"></i></div>
                <div class="fw-bold text-dark small lh-sm">Stock In (Bulk Buy)</div>
                <div class="text-muted" style="font-size:0.72rem;">اکٹھا بلڈ خریدیں</div>
            </div>
        </a>
    </div>
    <?php endif; ?>
    <?php if (has_perm('issues.view')): ?>
    <div class="col-6 col-md-4">
        <a href="<?= e(url('pages/bulk_sale.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-warning-subtle text-center p-2 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-warning-subtle text-warning mb-1" style="width:38px;height:38px;"><i class="bi bi-truck fs-5"></i></div>
                <div class="fw-bold text-dark small lh-sm">Stock Out (Bulk Sale)</div>
                <div class="text-muted" style="font-size:0.72rem;">پارٹی / ہسپتال بلک سیل</div>
            </div>
        </a>
    </div>
    <?php endif; ?>
    <div class="col-6 col-md-4">
        <div class="bbms-stat-card border-danger-subtle text-center p-2 h-100 position-relative d-flex flex-column justify-content-between">
            <a href="<?= e(url('pages/requests.php?open=1')) ?>" class="stretched-link text-decoration-none">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger-subtle text-danger mb-1" style="width:38px;height:38px;"><i class="bi bi-journal-medical fs-5"></i></div>
                <div class="fw-bold text-dark small lh-sm">People Waiting for Blood <span class="badge bg-danger-subtle text-danger ms-1"><?= (int)($reqStats['pending_requests'] ?? 0) ?></span></div>
            </a>
            <?php if (has_perm('requests.create')): ?>
            <div class="mt-1" style="position:relative;z-index:2;">
                <a href="<?= e(url('pages/requests.php?action=new')) ?>" class="btn btn-sm btn-blood py-0 px-2 w-100" style="font-size:0.72rem;">+ New Request</a>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-6 col-md-4">
        <a href="<?= e(url('pages/pending_stock.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card <?= $pendingStockCount > 0 ? 'border-warning bg-warning-subtle' : 'border-secondary-subtle' ?> text-center p-2 h-100 d-flex flex-column justify-content-center">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle <?= $pendingStockCount > 0 ? 'bg-warning text-dark' : 'bg-warning-subtle text-warning' ?> mx-auto mb-1" style="width:38px;height:38px;"><i class="bi bi-hourglass-split fs-5"></i></div>
                <div class="fw-bold text-dark small lh-sm">Pending Stock <span class="badge <?= $pendingStockCount > 0 ? 'bg-dark text-warning' : 'bg-secondary-subtle text-secondary' ?> ms-1"><?= $pendingStockCount ?></span></div>
                <div class="text-muted" style="font-size:0.72rem;">پینڈنگ اسٹاک</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-4">
        <a href="<?= e(url('pages/shift_sheet.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-success-subtle text-center p-2 h-100 d-flex flex-column justify-content-center">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-success-subtle text-success mx-auto mb-1" style="width:38px;height:38px;"><i class="bi bi-file-earmark-richtext fs-5"></i></div>
                <div class="fw-bold text-dark small lh-sm">Shift Register Sheet</div>
                <div class="mt-1"><span class="badge bg-success-subtle text-success" style="font-size:0.7rem;">Today Cash: <?= format_money($todayTotals['net_cash_hand'] ?? 0) ?></span></div>
            </div>
        </a>
    </div>
</div>

<!-- ROW 4: Blood Available Right Now (8 Groups: +ve Left / -ve Right on mobile, 4x2 on desktop) -->
<?php
$renderSimpleBgTile = function (array $bgItem) use ($bgMap): string {
    $bgCode = $bgItem['item_code'];
    $avail = (int)($bgMap[$bgCode]['available_qty'] ?? 0);
    $critThresh = (int)($bgItem['meta']['critical_threshold'] ?? 2);
    $lowThresh = (int)($bgItem['meta']['low_threshold'] ?? 5);
    $badge = $avail === 0
        ? '<span class="badge bg-danger">Out of Stock</span>'
        : ($avail <= $critThresh ? '<span class="badge bg-danger">Very Low</span>' : ($avail <= $lowThresh ? '<span class="badge bg-warning text-dark">Low</span>' : '<span class="badge bg-success-subtle text-success">Available</span>'));
    $levelCls = $avail <= $critThresh ? 'level-critical' : ($avail <= $lowThresh ? 'level-low' : '');
    $html = '<div class="col-12 col-md-3"><div class="bbms-blood-tile text-center ' . $levelCls . '">';
    $html .= '<div class="d-flex justify-content-between align-items-center gap-1 mb-1">';
    $html .= '<span class="fw-bold text-danger text-nowrap" style="font-size:clamp(1.02rem,4vw,1.35rem);">' . e(format_blood_group($bgCode)) . '</span>';
    $html .= $badge . '</div>';
    $html .= '<div class="fs-5 fw-bold my-1">' . $avail . ' <span class="small fw-normal text-muted">Bag' . ($avail === 1 ? '' : 's') . ' Ready</span></div>';
    $html .= '<div class="d-flex gap-1 mt-2">';
    $html .= '<a href="' . e(url('pages/inventory.php?blood_group=' . urlencode($bgCode) . '&status=Available')) . '" class="btn btn-sm btn-outline-dark flex-fill">Issue</a>';
    if (has_perm('emergency_finder.view') || has_perm('donations.create')) {
        $findHref = has_perm('emergency_finder.view')
            ? url('pages/emergency_finder.php?blood_group=' . urlencode($bgCode))
            : url('pages/quick_donate.php?blood_group=' . urlencode($bgCode));
        $addHref = url('pages/quick_donate.php?blood_group=' . urlencode($bgCode));
        $html .= '<button type="button" class="btn btn-sm btn-outline-danger flex-fill dash-donor-choice-btn"'
            . ' data-bg-code="' . e($bgCode) . '"'
            . ' data-bg-label="' . e(format_blood_group($bgCode)) . '"'
            . ' data-find-url="' . e($findHref) . '"'
            . ' data-add-url="' . e($addHref) . '"'
            . ' data-bs-toggle="modal" data-bs-target="#dashDonorChoiceModal">Donors</button>';
    }
    $html .= '</div>';
    if (has_perm('inventory.create') || has_perm('issues.view')) {
        $html .= '<div class="d-flex gap-1 mt-1">';
        if (has_perm('inventory.create')) {
            $html .= '<a href="' . e(url('pages/stock_purchase.php?blood_group=' . urlencode($bgCode))) . '" class="btn btn-sm btn-outline-primary flex-fill fw-semibold" title="Stock In ' . e(format_blood_group($bgCode)) . '"><i class="bi bi-arrow-down-circle me-1"></i>In</a>';
        }
        if (has_perm('issues.view')) {
            $html .= '<a href="' . e(url('pages/bulk_sale.php?blood_group=' . urlencode($bgCode))) . '" class="btn btn-sm btn-outline-danger flex-fill fw-semibold" title="Stock Out ' . e(format_blood_group($bgCode)) . '"><i class="bi bi-arrow-up-circle me-1"></i>Out</a>';
        }
        $html .= '</div>';
    }
    $html .= '</div></div>';
    return $html;
};
?>
<div class="bbms-card mb-3">
    <div class="bbms-card-header">
        <span><i class="bi bi-droplet-fill text-danger me-2"></i>Blood Available Right Now (دستیاب بلڈ گروپس)</span>
        <div class="d-flex gap-2 align-items-center">
            <button type="button" id="btnRefreshDashGrid" class="btn btn-sm btn-outline-success py-0 px-2 fw-semibold" onclick="window.location.reload()"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>
            <a href="<?= e(url('pages/inventory.php?status=Available')) ?>" class="btn btn-sm btn-outline-secondary">View All Bags</a>
        </div>
    </div>
    <div class="p-3">
        <div class="row g-2">
            <div class="col-6 col-md-12">
                <div class="row g-2">
                    <?php foreach ($posBgLookups as $bgItem): echo $renderSimpleBgTile($bgItem); endforeach; ?>
                </div>
            </div>
            <div class="col-6 col-md-12">
                <div class="row g-2">
                    <?php foreach ($negBgLookups as $bgItem): echo $renderSimpleBgTile($bgItem); endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ROW 7: Consumable Items (Below Blood Groups, all 9 compact in 1 row) -->
<?php if (has_perm('inventory.view')): ?>
<div class="bbms-card mb-2">
    <div class="bbms-card-header py-1 px-2 small">
        <span class="fw-bold"><i class="bi bi-box2-heart text-primary me-1"></i>Consumable Items Stock (CPD Bags &amp; Screening Kits)</span>
        <a href="<?= e(url('pages/consumables.php')) ?>" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.72rem;"><i class="bi bi-plus-circle me-1"></i>Manage</a>
    </div>
    <div class="p-2">
        <style>
            .dash-cons-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(92px, 1fr)); gap: 6px; }
        </style>
        <div class="dash-cons-grid">
            <?php foreach ($consumableItems as $ci):
                $cQty = (int)$ci['quantity'];
                $cLow = (int)$ci['low_threshold'];
                $cColor = $cQty === 0 ? 'text-danger' : ($cQty <= $cLow ? 'text-warning' : 'text-success');
            ?>
            <a href="<?= e(url('pages/consumables.php')) ?>" class="text-decoration-none">
                <div class="border rounded px-1 py-1 text-center bg-light-subtle h-100">
                    <div class="fw-semibold text-dark text-truncate" style="font-size:0.7rem;" title="<?= e($ci['item_name']) ?>"><?= e($ci['item_name']) ?></div>
                    <div class="fs-6 fw-bold <?= $cColor ?> lh-sm"><?= $cQty ?></div>
                    <div class="text-muted" style="font-size:0.65rem;"><?= e($ci['unit_label']) ?></div>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ROW 8A: 4 Stock & Operations Boxes (Whole Blood Stock | FFP Stock | Separation Only | Discard) -->
<div class="row g-2 mb-2">
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card border-danger-subtle bg-danger-subtle bg-opacity-50 h-100 d-flex flex-column justify-content-between p-2 px-3 position-relative">
            <a href="<?= e(url('pages/inventory.php?exclude_ffp=1&status=Available')) ?>" class="stretched-link text-decoration-none">
                <div class="d-flex align-items-center justify-content-between gap-1 mb-1">
                    <span class="badge bg-danger">Whole Blood Stock</span>
                    <i class="bi bi-droplet-fill text-danger"></i>
                </div>
                <div class="fs-4 fw-bold text-dark lh-sm"><?= $wbAvailableCount ?> <span class="small fw-normal text-muted">Bags</span></div>
                <div class="small text-muted">Issue / Discard / Labels</div>
            </a>
            <?php if (has_perm('inventory.create')): ?>
            <div class="mt-2" style="position:relative;z-index:2;">
                <a href="<?= e(url('pages/stock_purchase.php')) ?>" class="btn btn-sm btn-danger py-1 px-2 w-100 fw-semibold"><i class="bi bi-plus-circle me-1"></i>Stock In</a>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card border-info-subtle bg-info-subtle h-100 d-flex flex-column justify-content-between p-2 px-3 position-relative">
            <a href="<?= e(url($ffpCompId > 0 ? 'pages/inventory.php?component_id=' . $ffpCompId . '&status=Available' : 'pages/inventory.php?status=Available')) ?>" class="stretched-link text-decoration-none">
                <div class="d-flex align-items-center justify-content-between gap-1 mb-1">
                    <span class="badge bg-info text-dark">FFP Stock</span>
                    <span class="small text-muted d-none d-sm-inline">Plasma</span>
                </div>
                <div class="fs-4 fw-bold text-dark lh-sm"><?= $ffpAvailableCount ?> <span class="small fw-normal text-muted">Bags</span></div>
                <div class="small text-muted">Fresh Frozen Plasma</div>
            </a>
            <?php if (has_perm('inventory.create')): ?>
            <div class="mt-2" style="position:relative;z-index:2;">
                <a href="<?= e(url('pages/stock_purchase.php?preset=ffp')) ?>" class="btn btn-sm btn-primary py-1 px-2 w-100 fw-semibold"><i class="bi bi-plus-circle me-1"></i>Add FFP</a>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <a href="<?= e(url('pages/separation_only.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-warning-subtle bg-warning-subtle bg-opacity-50 h-100 d-flex flex-column justify-content-between p-2 px-3">
                <div>
                    <div class="d-flex align-items-center justify-content-between gap-1 mb-1">
                        <span class="badge bg-warning text-dark">Separation Only</span>
                        <i class="bi bi-layers-half text-warning"></i>
                    </div>
                    <div class="fs-4 fw-bold text-dark lh-sm"><?= (int)($progTotals['separation_count'] ?? 0) ?> <span class="small fw-normal text-muted"><?= $progScope === 'shift' ? 'This Shift' : 'Today' ?></span></div>
                    <div class="small text-muted">PCV / FFP / PLT سیپریشن</div>
                </div>
                <div class="mt-2">
                    <span class="btn btn-sm btn-warning text-dark py-1 px-2 w-100 fw-semibold">Open Service</span>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card border-secondary-subtle bg-secondary-subtle bg-opacity-50 h-100 d-flex flex-column justify-content-between p-2 px-3 position-relative">
            <a href="<?= e(url('pages/inventory.php?status=Available&discard_mode=1')) ?>" class="stretched-link text-decoration-none">
                <div class="d-flex align-items-center justify-content-between gap-1 mb-1">
                    <span class="badge bg-dark text-white">Discard</span>
                    <i class="bi bi-trash3 text-secondary"></i>
                </div>
                <div class="fs-4 fw-bold text-dark lh-sm"><?= $discardedTodayCount ?> <span class="small fw-normal text-muted">Today</span></div>
                <div class="small text-muted">Total Discarded: <strong><?= $discardedTotalCount ?></strong></div>
            </a>
            <div class="mt-2" style="position:relative;z-index:2;">
                <a href="<?= e(url('pages/inventory.php?status=Discarded')) ?>" class="btn btn-sm btn-dark py-1 px-2 w-100 fw-semibold"><i class="bi bi-list-ul me-1"></i>Discarded Bags</a>
            </div>
        </div>
    </div>
</div>

<!-- ROW 8B: 4 Compact Summary Boxes (Open Patients | Open Requests | Expiring in 7 Days | Active Donor List) -->
<div class="row g-2 mb-3">
    <div class="col-6 col-md-3">
        <?php $dashOpenPatientsCount = (int)db_fetch_val("SELECT COUNT(*) FROM patients WHERE is_deleted = 0"); ?>
        <a href="<?= e(url('pages/patients.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-primary-subtle h-100 d-flex flex-column justify-content-between p-2 px-3">
                <div>
                    <div class="d-flex align-items-center justify-content-between gap-1">
                        <span class="text-muted small fw-semibold">Open Patients</span>
                        <i class="bi bi-person-vcard text-primary"></i>
                    </div>
                    <div class="fs-4 fw-bold text-primary lh-sm my-1"><?= $dashOpenPatientsCount ?></div>
                </div>
                <div class="small text-muted">Patient List / Record &rarr;</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="<?= e(url('pages/requests.php?open=1')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card h-100 d-flex flex-column justify-content-between p-2 px-3">
                <div>
                    <div class="text-muted small fw-semibold">Open Requests</div>
                    <div class="fs-4 fw-bold text-danger lh-sm my-1"><?= (int)($reqStats['pending_requests'] ?? 0) ?></div>
                </div>
                <div class="small text-muted">Emergency: <strong><?= (int)($reqStats['emergency_requests'] ?? 0) ?></strong></div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <?php
        $dashExpiredPastCount = (int)db_fetch_val(
            "SELECT COUNT(*) FROM blood_units WHERE is_deleted = 0 AND ((inventory_status IN ('Available','Reserved') AND expiry_date < CURDATE()) OR inventory_status = 'Expired')"
        );
        $dashExp3Count = (int)db_fetch_val(
            "SELECT COUNT(*) FROM blood_units WHERE is_deleted = 0 AND inventory_status IN ('Available','Reserved') AND expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 3 DAY)"
        );
        $expCardHref = $dashExpiredPastCount > 0
            ? url('pages/inventory.php?expiring=expired&sort=fefo')
            : url('pages/inventory.php?expiring=' . $expUrgentDays . '&sort=fefo');
        ?>
        <div class="bbms-stat-card <?= $dashExpiredPastCount > 0 ? 'border-danger bg-danger-subtle bg-opacity-25' : 'border-warning-subtle bg-warning-subtle bg-opacity-25' ?> h-100 d-flex flex-column justify-content-between p-2 px-3 position-relative">
            <a href="<?= e($expCardHref) ?>" class="stretched-link text-decoration-none">
                <div class="d-flex align-items-center justify-content-between gap-1">
                    <span class="text-dark small fw-bold">Expiring in <?= $expUrgentDays ?> Days</span>
                    <i class="bi bi-hourglass-split <?= $dashExpiredPastCount > 0 ? 'text-danger' : 'text-warning' ?>"></i>
                </div>
                <div class="d-flex align-items-baseline flex-wrap gap-2 my-1">
                    <span class="fs-4 fw-bold text-warning-emphasis lh-sm"><?= (int)($invSummary['exp_7_days'] ?? 0) ?></span>
                    <?php if ($dashExp3Count > 0): ?>
                    <span class="badge bg-warning text-dark">3-Day: <?= $dashExp3Count ?></span>
                    <?php endif; ?>
                    <?php if ($dashExpiredPastCount > 0): ?>
                    <span class="badge bg-danger">Expired: <?= $dashExpiredPastCount ?></span>
                    <?php endif; ?>
                </div>
            </a>
            <div class="d-flex gap-1 flex-wrap small" style="position:relative;z-index:2;">
                <?php if ($dashExpiredPastCount > 0): ?>
                <a href="<?= e(url('pages/inventory.php?expiring=expired&sort=fefo')) ?>" class="btn btn-sm btn-danger py-0 px-2 fw-semibold" style="font-size:0.7rem;">Expired (<?= $dashExpiredPastCount ?>)</a>
                <?php endif; ?>
                <a href="<?= e(url('pages/inventory.php?expiring=3&sort=fefo')) ?>" class="btn btn-sm btn-warning text-dark py-0 px-2 fw-semibold" style="font-size:0.7rem;">3-Day (<?= $dashExp3Count ?>)</a>
                <a href="<?= e(url('pages/inventory.php?expiring=' . $expUrgentDays . '&sort=fefo')) ?>" class="btn btn-sm btn-outline-dark py-0 px-2 fw-semibold" style="font-size:0.7rem;">7-Day</a>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="bbms-stat-card border-primary-subtle bg-primary-subtle bg-opacity-25 h-100 position-relative d-flex flex-column justify-content-between p-2 px-3">
            <a href="<?= e(url('pages/donors.php?status=Active')) ?>" class="stretched-link text-decoration-none">
                <div class="text-muted small fw-semibold">Active Donor List</div>
                <div class="fs-4 fw-bold text-primary lh-sm my-1"><?= (int)($donorStats['active_donors'] ?? 0) ?></div>
                <div class="small text-muted">Registered Lifesavers</div>
            </a>
            <?php if (has_perm('donations.create')): ?>
            <div class="mt-2" style="position:relative;z-index:2;">
                <a href="<?= e(url('pages/quick_donate.php?mode=register')) ?>" class="btn btn-sm btn-primary py-1 px-2 w-100 fw-semibold">+ Donor Entry</a>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($dashExpiredPastCount > 0 || $dashExp3Count > 0): ?>
<div class="alert <?= $dashExpiredPastCount > 0 ? 'alert-danger' : 'alert-warning' ?> py-2 px-3 mb-2 d-flex justify-content-between align-items-center flex-wrap gap-2 small bbms-no-print">
    <div>
        <i class="bi bi-exclamation-triangle-fill me-1"></i>
        <strong>Expiry Watch Alert:</strong>
        <?php if ($dashExpiredPastCount > 0): ?>
            <span class="fw-bold"><?= $dashExpiredPastCount ?> Expired Bag(s)</span> abhi tak Stock mein hain — inki <strong>Expiry Extend</strong> karein ya <strong>Discard</strong> karein.
        <?php endif; ?>
        <?php if ($dashExp3Count > 0): ?>
            <?= $dashExpiredPastCount > 0 ? ' &bull; ' : '' ?><strong><?= $dashExp3Count ?> Bag(s)</strong> aglay 3 din mein expire ho rahe hain.
        <?php endif; ?>
    </div>
    <div class="d-flex gap-1">
        <?php if ($dashExpiredPastCount > 0): ?>
        <a href="<?= e(url('pages/inventory.php?expiring=expired&sort=fefo')) ?>" class="btn btn-sm btn-danger py-0 px-2 fw-semibold">Review Expired (<?= $dashExpiredPastCount ?>)</a>
        <?php endif; ?>
        <?php if ($dashExp3Count > 0): ?>
        <a href="<?= e(url('pages/inventory.php?expiring=3&sort=fefo')) ?>" class="btn btn-sm btn-warning text-dark py-0 px-2 fw-semibold">3-Day Watch (<?= $dashExp3Count ?>)</a>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- ROW 9: Daily Working, Live Entries, Daily Expense & Shift Control (Unified Home Workspace) -->
<?php
$dashDailyExpenses = array_values(array_filter(
    $dailyProgress['expense_rows'] ?? [],
    fn($er) => ($er['category'] ?? '') === 'Daily Expense'
));
$dashDailyExpTotal = 0.0;
foreach ($dashDailyExpenses as $deRow) {
    $dashDailyExpTotal += (float)$deRow['amount'];
}
$dashShiftHref = ($progScope === 'shift' && $openShiftNow)
    ? 'pages/shift_sheet.php?shift_id=' . (int)$openShiftNow['id']
    : (($progScope === 'last_shift' && !empty($lastClosedShift))
        ? 'pages/shift_sheet.php?shift_id=' . (int)$lastClosedShift['id']
        : 'pages/shift_sheet.php?date=' . urlencode($progressDate));
$dashLabHref = ($progScope === 'shift' && $openShiftNow)
    ? 'pages/lab_register.php?date=' . urlencode($progressDate) . '&scope=shift&shift_id=' . (int)$openShiftNow['id']
    : 'pages/lab_register.php?date=' . urlencode($progressDate) . '&scope=day';
?>
<div class="bbms-card mb-3" id="dashDailyWorking">
    <div class="bbms-card-header flex-wrap gap-2">
        <div class="d-flex align-items-center flex-wrap gap-2">
            <span><i class="bi bi-calendar2-check text-success me-2"></i>Daily Working &amp; Progress (<?= e(format_date($progressDate)) ?>)</span>
            <?php if ($openShiftNow): ?>
                <div class="btn-group btn-group-sm bbms-no-print">
                    <a href="<?= e(url('pages/dashboard.php?prog_scope=shift')) ?>" class="btn <?= $progScope === 'shift' ? 'btn-primary fw-semibold' : 'btn-outline-primary' ?> py-0 px-2" title="<?= e(($openShiftNow['shift_code'] ?? '') . ' — ' . format_date((string)($openShiftNow['shift_date'] ?? $progressDate))) ?>">Active Shift (<?= e($openShiftNow['staff_name']) ?>)</a>
                    <?php if ($lastClosedShift): ?>
                    <a href="<?= e(url('pages/dashboard.php?prog_scope=last_shift')) ?>" class="btn <?= $progScope === 'last_shift' ? 'btn-secondary fw-semibold' : 'btn-outline-secondary' ?> py-0 px-2">Last Shift</a>
                    <?php endif; ?>
                    <a href="<?= e(url('pages/dashboard.php?prog_scope=day&progress_date=' . urlencode($progressDate))) ?>" class="btn <?= $progScope === 'day' ? 'btn-dark fw-semibold' : 'btn-outline-dark' ?> py-0 px-2">Full Day</a>
                </div>
            <?php else: ?>
                <form method="post" class="d-inline-flex align-items-center gap-1 bbms-no-print">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="start_shift">
                    <input type="hidden" name="opening_cash" value="0">
                    <button type="submit" class="btn btn-sm btn-success py-0 px-2 fw-semibold"><i class="bi bi-play-circle me-1"></i>Start My Shift</button>
                </form>
            <?php endif; ?>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <form method="get" class="d-flex align-items-center gap-1">
                <input type="text" name="progress_date" data-pk-date="1" class="form-control form-control-sm" style="width:115px;" value="<?= e(date('d/m/Y', strtotime($progressDate))) ?>" placeholder="DD/MM/YYYY">
                <button type="submit" class="btn btn-sm btn-outline-dark py-0 px-2">View</button>
            </form>
        </div>
    </div>
    <div class="p-3">
        <?php
        $activityTimeline = [];
        $dashSepIssueMeta = [];
        $dashIssuedIds = [];
        foreach (($dailyProgress['stock_out_rows'] ?? []) as $po) {
            $issId = (int)$po['issue_id'];
            $dashIssuedIds[$issId] = true;
            if (!empty($po['sep_code'])) {
                $dashSepIssueMeta[$issId] = $po;
                continue; // Merged into single Separation Only row below
            }
            $ts = (int)strtotime((string)$po['issue_datetime']);
            $activityTimeline[] = [
                'sort_ts' => $ts,
                'sort_seq' => 200000 + $issId,
                'kind' => 'out',
                'is_sep' => false,
                'row' => $po,
            ];
        }
        foreach (($dailyProgress['direct_bleed_rows'] ?? []) as $dbRow) {
            $dashIssuedIds[(int)$dbRow['issue_id']] = true;
            $ts = (int)strtotime((string)$dbRow['issue_datetime']);
            $activityTimeline[] = [
                'sort_ts' => $ts,
                'sort_seq' => 250000 + (int)$dbRow['issue_id'],
                'kind' => 'direct_bleed',
                'is_sep' => false,
                'row' => $dbRow,
            ];
        }
        $purchInGroups = [];
        foreach (($dailyProgress['stock_in_rows'] ?? []) as $pi) {
            $isSepIn = (($pi['donation_type'] ?? '') === 'Separation Only' || stripos((string)($pi['notes'] ?? ''), 'Separation Only') !== false);
            if ($isSepIn) {
                continue; // Merged into single Separation Only row below
            }
            $ts = (int)strtotime((string)(!empty($pi['approved_at']) ? $pi['approved_at'] : ($pi['collection_datetime'] ?: $pi['created_at'])));
            if (($pi['donor_type'] ?? '') === 'External Purchase' && empty($pi['approved_at'])) {
                $pSortDt = (string)($pi['created_at'] ?: $pi['collection_datetime']);
                $pGrpKey = strtolower(trim(preg_replace('/\s+/', ' ', (string)($pi['source_name'] ?? ''))))
                    . '|' . substr($pSortDt, 0, 16)
                    . '|' . strtolower(trim((string)($pi['staff_name'] ?? 'Staff')));
                $purchInGroups[$pGrpKey][] = ['row' => $pi, 'ts' => $ts];
                continue;
            }
            $activityTimeline[] = [
                'sort_ts' => $ts,
                'sort_seq' => 100000 + (int)$pi['id'],
                'kind' => 'in',
                'is_sep' => false,
                'row' => $pi,
            ];
        }
        $mergedPurchExpIds = [];
        $allExpRows = $dailyProgress['expense_rows'] ?? [];
        foreach ($purchInGroups as $pItems) {
            $firstPi = $pItems[0]['row'];
            $firstTs = $pItems[0]['ts'];
            $pSrcNorm = strtolower(trim(preg_replace('/\s+/', ' ', (string)($firstPi['source_name'] ?? ''))));
            $matchedExp = null;
            foreach ($allExpRows as $exCand) {
                $exCandId = (int)($exCand['id'] ?? 0);
                if (isset($mergedPurchExpIds[$exCandId])) continue;
                if (!in_array((string)($exCand['category'] ?? ''), ['Blood Bags Purchase', 'Blood Stock Purchase'], true)) continue;
                $exVNorm = strtolower(trim(preg_replace('/\s+/', ' ', (string)($exCand['vendor_name'] ?? ''))));
                if ($exVNorm !== $pSrcNorm) continue;
                $exCandTs = (int)strtotime((string)($exCand['created_at'] ?: $exCand['expense_date']));
                if (abs($exCandTs - $firstTs) <= 60) {
                    $matchedExp = $exCand;
                    $mergedPurchExpIds[$exCandId] = true;
                    break;
                }
            }
            $compCounts = [];
            $bagNos = [];
            $groupUnitIds = [];
            foreach ($pItems as $pItem) {
                $pu = $pItem['row'];
                $groupUnitIds[] = (int)$pu['id'];
                $pBg = $pu['confirmed_blood_group'] ?: $pu['initial_blood_group'];
                $cShort = $pu['comp_short'] ?? 'WB';
                $k = $pBg . '|' . $cShort;
                $compCounts[$k] = ($compCounts[$k] ?? 0) + 1;
                $bNo = bbms_display_bag_no($pu['barcode'] ?? '');
                if ($bNo !== '') $bagNos[] = $bNo;
            }
            $firstPi['is_purch_group'] = true;
            $firstPi['group_count'] = count($pItems);
            $firstPi['group_comps'] = $compCounts;
            $firstPi['group_bags'] = $bagNos;
            $firstPi['group_unit_ids'] = $groupUnitIds;
            $firstPi['matched_exp'] = $matchedExp;
            $activityTimeline[] = [
                'sort_ts' => $firstTs,
                'sort_seq' => 100000 + (int)$firstPi['id'],
                'kind' => 'in',
                'is_sep' => false,
                'row' => $firstPi,
            ];
        }
        foreach (($dailyProgress['separation_rows'] ?? []) as $sp) {
            $ts = (int)strtotime((string)$sp['created_at']);
            $activityTimeline[] = [
                'sort_ts' => $ts,
                'sort_seq' => 300000 + (int)$sp['id'],
                'kind' => 'sep_order',
                'is_sep' => true,
                'row' => $sp,
            ];
        }
        foreach ($allExpRows as $exRow) {
            if (isset($mergedPurchExpIds[(int)($exRow['id'] ?? 0)])) {
                continue; // Already consolidated into grouped Stock In row
            }
            $ts = (int)strtotime((string)($exRow['created_at'] ?: $exRow['expense_date']));
            $activityTimeline[] = [
                'sort_ts' => $ts,
                'sort_seq' => 400000 + (int)$exRow['id'],
                'kind' => 'expense',
                'is_sep' => false,
                'row' => $exRow,
            ];
        }
        foreach (($dailyProgress['payment_rows'] ?? []) as $pyRow) {
            $pyIssId = (int)($pyRow['issue_id'] ?? 0);
            if ($pyIssId > 0 && isset($dashIssuedIds[$pyIssId])) {
                continue;
            }
            $ts = (int)strtotime((string)($pyRow['created_at'] ?: $pyRow['payment_date']));
            $activityTimeline[] = [
                'sort_ts' => $ts,
                'sort_seq' => 500000 + (int)$pyRow['id'],
                'kind' => 'receipt',
                'is_sep' => false,
                'row' => $pyRow,
            ];
        }
        foreach (($dailyProgress['consumable_movements'] ?? []) as $cmRow) {
            $ts = (int)strtotime((string)$cmRow['created_at']);
            $activityTimeline[] = [
                'sort_ts' => $ts,
                'sort_seq' => 600000 + (int)$cmRow['id'],
                'kind' => 'consumable',
                'is_sep' => false,
                'row' => $cmRow,
            ];
        }
        $expOnDate = $dailyProgress['expired_on_date_rows'] ?? [];
        if (!empty($expOnDate)) {
            $expGroups = [];
            $expBags = [];
            foreach ($expOnDate as $eu) {
                $eBg = $eu['confirmed_blood_group'] ?: $eu['initial_blood_group'];
                $eComp = $eu['comp_short'] ?? 'WB';
                $ek = $eBg . '|' . $eComp;
                $expGroups[$ek] = ($expGroups[$ek] ?? 0) + 1;
                $ebNo = bbms_display_bag_no($eu['barcode'] ?? '');
                if ($ebNo !== '') $expBags[] = $ebNo;
            }
            $activityTimeline[] = [
                'sort_ts' => strtotime($progressDate . ' 23:59:59') ?: time(),
                'sort_seq' => 700000,
                'kind' => 'expired_watch',
                'is_sep' => false,
                'row' => [
                    'count' => count($expOnDate),
                    'groups' => $expGroups,
                    'bags' => $expBags,
                    'expiry_date' => $progressDate,
                ],
            ];
        }
        usort($activityTimeline, static function (array $a, array $b): int {
            $c = $a['sort_ts'] <=> $b['sort_ts'];
            return $c !== 0 ? $c : ($a['sort_seq'] <=> $b['sort_seq']);
        });
        ?>
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2 bbms-no-print">
            <div class="btn-group btn-group-sm" role="group" id="dashActFilterBtns">
                <button type="button" class="btn btn-dark active" data-act-filter="all">All (<?= count($activityTimeline) ?>)</button>
                <button type="button" class="btn btn-outline-primary" data-act-filter="in">Stock In</button>
                <button type="button" class="btn btn-outline-danger" data-act-filter="out">Stock Out</button>
                <button type="button" class="btn btn-outline-warning text-dark" data-act-filter="sep">Separation (<?= (int)($progTotals['separation_count'] ?? 0) ?>)</button>
                <button type="button" class="btn btn-outline-info text-dark" data-act-filter="due">Due</button>
                <button type="button" class="btn btn-outline-secondary" data-act-filter="exp">Expense</button>
            </div>
            <div class="d-flex align-items-center gap-1">
                <input type="text" id="dashActSearch" class="form-control form-control-sm" style="width:185px;" placeholder="Filter patient, bag, time...">
                <button type="button" id="dashActExpandBtn" class="btn btn-sm btn-outline-dark text-nowrap fw-semibold" title="View all entries in full screen">
                    <i class="bi bi-arrows-fullscreen me-1"></i><span>Full View</span>
                </button>
            </div>
        </div>
        <style>
            #dashActTableWrap.dash-act-fullscreen {
                position: fixed !important;
                inset: 10px !important;
                z-index: 1060 !important;
                background: #fff !important;
                border: 2px solid #0f172a !important;
                border-radius: 10px !important;
                box-shadow: 0 20px 60px rgba(15, 23, 42, 0.35) !important;
                max-height: none !important;
                height: calc(100vh - 20px) !important;
                padding: 12px !important;
                margin: 0 !important;
                overflow: auto !important;
            }
            #dashActFsBar { display: none; }
            #dashActTableWrap.dash-act-fullscreen #dashActFsBar { display: flex !important; }
        </style>
        <?php $dashCanMutateRow = ($progScope !== 'last_shift' || is_admin()); ?>
        <div class="table-responsive bbms-scroll-table mb-3" id="dashActTableWrap">
            <div id="dashActFsBar" class="justify-content-between align-items-center mb-2 pb-2 border-bottom flex-wrap gap-2">
                <strong class="small text-dark"><i class="bi bi-table me-1"></i>Daily Working &amp; Progress — Full View (<?= e(format_date($progressDate)) ?>)</strong>
                <div class="d-flex align-items-center gap-2">
                    <a href="<?= e(url($dashShiftHref)) ?>" class="btn btn-sm btn-danger fw-semibold py-0 px-3">
                        <i class="bi bi-printer me-1"></i>Print / Shift Register Sheet
                    </a>
                    <button type="button" id="dashActExitFsBtn" class="btn btn-sm btn-dark fw-semibold py-0 px-3"><i class="bi bi-fullscreen-exit me-1"></i>Close Full View (Esc)</button>
                </div>
            </div>
            <table id="dashActivityTable" class="table table-sm table-hover align-middle mb-0 small" data-sortable="1" data-init-sort-col="1" data-init-sort-dir="desc">
                <thead class="table-light sticky-top">
                    <tr><th style="width:32px;" data-no-sort="1" data-row-num="1">#</th><th>Time</th><th>Type</th><th>Patient / Donor / Source</th><th>Blood / Detail</th><th class="text-center bbms-no-print" style="width:128px;">Docs</th><th class="text-end" style="width:118px;">Amount</th><th class="text-center bbms-no-print" style="width:94px;">Return</th><th style="width:70px;">Staff</th></tr>
                </thead>
                <tbody>
                    <?php $actSerial = 0; foreach ($activityTimeline as $act):
                        $actSerial++;
                        $ts = (int)$act['sort_ts'];
                        if ($act['kind'] === 'out' || $act['kind'] === 'sep_out' || $act['kind'] === 'direct_bleed'):
                            $po = $act['row'];
                            $isDirectBleed = ($act['kind'] === 'direct_bleed');
                            $typeLabel = $isDirectBleed ? 'Direct Bleed' : ($act['is_sep'] ? 'Separation Out' : 'Stock Out');
                            $bagsStr = bbms_format_bags_list($po['bags_list'] ?? '');
                            $donorStr = trim((string)($po['donor_names'] ?? ''));
                            $filterCat = $isDirectBleed ? 'direct' : ($act['is_sep'] ? 'sep out' : 'out');
                            if ((float)($po['balance_amount'] ?? 0) > 0.009) {
                                $filterCat .= ' due';
                            }
                            $hospDisp = trim((string)($po['hospital_name'] ?? ''));
                            $partyDisp = trim((string)($po['bill_party_name'] ?? ''));
                            if ($partyDisp !== '' && strcasecmp($partyDisp, $hospDisp) !== 0) {
                                $hospDisp = ($hospDisp !== '' ? ($hospDisp . ' • ') : '') . 'Party: ' . $partyDisp;
                            }
                            $searchStr = strtolower($typeLabel . ' ' . $po['patient_name'] . ' ' . $hospDisp . ' ' . $donorStr . ' ' . $bagsStr . ' ' . ($po['sep_code'] ?? '') . ' ' . date('h:i A', $ts));
                            $issId = (int)$po['issue_id'];
                    ?>
                    <tr class="dash-act-row" data-act-cat="<?= e($filterCat) ?>" data-search="<?= e($searchStr) ?>">
                        <td class="text-muted fw-semibold dash-row-num"><?= $actSerial ?></td>
                        <td class="text-nowrap" data-sort-val="<?= $ts ?>"><?= e(date('h:i A', $ts)) ?></td>
                        <td data-sort-val="<?= e($typeLabel) ?>">
                            <?php if ($isDirectBleed): ?>
                            <span class="badge bg-info text-dark fw-bold px-2 py-2" style="font-size:0.82rem;">Direct Bleed</span>
                            <?php else: ?>
                            <span class="badge bg-danger text-white fw-bold px-3 py-2" style="font-size:0.86rem;">Stock Out</span>
                            <?php if ($act['is_sep']): ?><span class="badge bg-warning text-dark ms-1 px-2 py-1">Separation</span><?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td data-sort-val="<?= e(strtolower($po['patient_name'] ?: $hospDisp)) ?>">
                            <div class="fw-semibold"><?= e($po['patient_name']) ?></div>
                            <small class="text-muted">
                                <?= $donorStr !== '' ? 'Donor: ' . e($donorStr) : '' ?>
                                <?= ($donorStr !== '' && $hospDisp !== '') ? ' &bull; ' : '' ?>
                                <?= e($hospDisp) ?>
                                <?= !empty($po['sep_code']) ? ' &bull; ' . e($po['sep_code']) : '' ?>
                                <?= !empty($po['ref_by']) ? ' &bull; Ref: ' . e($po['ref_by']) : '' ?>
                            </small>
                        </td>
                        <td data-sort-val="<?= e(strtolower($bagsStr)) ?>"><?= (int)$po['bag_qty'] ?> Bag(s) &bull; <small><?= e($bagsStr) ?></small></td>
                        <?php $poShare = (float)($po['share_amount'] ?? 0); $poSharePaid = !empty($po['share_paid']); ?>
                        <td class="text-center bbms-no-print">
                            <div class="d-inline-flex flex-wrap justify-content-center gap-1">
                                <?php if ($dashCanMutateRow && $poShare > 0.009 && !$poSharePaid): ?>
                                <form method="post" class="d-inline" onsubmit="return confirm('Mark Share (<?= e(format_money($poShare)) ?>) Paid in Cash?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="mark_issue_share_paid">
                                    <input type="hidden" name="issue_id" value="<?= $issId ?>">
                                    <input type="hidden" name="progress_date" value="<?= e($progressDate) ?>">
                                    <input type="hidden" name="prog_scope" value="<?= e($progScope) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-success py-0 px-1" style="font-size:0.72rem;">Pay Share</button>
                                </form>
                                <?php endif; ?>
                                <?php if (!$act['is_sep']): ?>
                                <a href="<?= e(url('pages/issue_report.php?id=' . $issId)) ?>" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.72rem;" title="Open Cross Match Report & Consent"><i class="bi bi-file-earmark-medical me-1"></i>Report</a>
                                <?php endif; ?>
                                <a href="<?= e(url('pages/issue_bill.php?id=' . $issId)) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" style="font-size:0.72rem;" title="Open Bill"><i class="bi bi-receipt me-1"></i>Bill</a>
                            </div>
                        </td>
                        <td class="text-end fw-bold" data-sort-val="<?= e(number_format((float)$po['total_amount'], 2, '.', '')) ?>">
                            <div class="<?= (float)$po['balance_amount'] > 0.009 ? 'text-primary' : 'text-success' ?>" style="font-size:0.9rem;"><?= format_money($po['total_amount']) ?></div>
                            <?php if ((float)$po['balance_amount'] > 0.009): ?><div class="text-danger fw-semibold" style="font-size:0.7rem;">Due <?= format_money($po['balance_amount']) ?></div><?php endif; ?>
                            <?php if ($poShare > 0.009): ?>
                            <div class="small <?= $poSharePaid ? 'text-success' : 'text-danger' ?>" style="font-size:0.68rem;">
                                Share: <?= format_money($poShare) ?> <?= $poSharePaid ? '✓' : '(Unpaid)' ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td class="text-center border-start bbms-no-print">
                            <?php if ($dashCanMutateRow && !$isDirectBleed && has_any_perm(['issues.issue', 'returns.create', 'inventory.create', 'finance.create'])): ?>
                            <?= bbms_render_return_issue_form(
                                $issId,
                                (string)($po['patient_name'] ?: $po['hospital_name']),
                                '<input type="hidden" name="progress_date" value="' . e($progressDate) . '"><input type="hidden" name="prog_scope" value="' . e($progScope) . '">',
                                'btn btn-sm btn-outline-danger py-0 px-1 text-nowrap'
                            ) ?>
                            <?php else: ?>
                            <span class="text-muted small">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="small text-muted text-nowrap"><?= e($po['issuer_name'] ?? $po['staff_name'] ?? '—') ?></td>
                    </tr>
                    <?php elseif ($act['kind'] === 'in' || $act['kind'] === 'sep_in'):
                            $pi = $act['row'];
                            $isPurchGrp = !empty($pi['is_purch_group']);
                            $matchedExp = $pi['matched_exp'] ?? null;
                            $piBg = $pi['confirmed_blood_group'] ?: $pi['initial_blood_group'];
                            $dispBagPi = bbms_display_bag_no($pi['barcode'] ?? '');
                            $linkedPat = trim((string)($pi['linked_patient_name'] ?? ''));
                            $linkedHosp = trim((string)($pi['linked_hospital_name'] ?? ''));
                            $linkedIssId = (int)($pi['linked_issue_id'] ?? 0);
                            $srcLbl = $act['is_sep'] ? 'Separation Only' : ($pi['donor_type'] === 'External Purchase' ? ($isPurchGrp ? 'Bulk Purchase (' . (int)$pi['group_count'] . ' Bags)' : 'Purchase') : 'Donor');
                            $typeLabel = $act['is_sep'] ? 'Separation In' : 'Stock In';
                            $filterCat = $act['is_sep'] ? 'sep in' : 'in';
                            $searchStr = strtolower($typeLabel . ' ' . $linkedPat . ' ' . $linkedHosp . ' ' . $pi['source_name'] . ' ' . $srcLbl . ' ' . $piBg . ' ' . $pi['comp_short'] . ' ' . $dispBagPi . ' ' . date('h:i A', $ts));
                    ?>
                    <tr class="dash-act-row" data-act-cat="<?= e($filterCat) ?>" data-search="<?= e($searchStr) ?>">
                        <td class="text-muted fw-semibold dash-row-num"><?= $actSerial ?></td>
                        <td class="text-nowrap" data-sort-val="<?= $ts ?>"><?= e(date('h:i A', $ts)) ?></td>
                        <td data-sort-val="<?= e($typeLabel) ?>">
                            <span class="badge bg-primary text-white fw-bold px-3 py-2" style="font-size:0.86rem;">Stock In</span>
                            <?php if ($act['is_sep']): ?><span class="badge bg-warning text-dark ms-1 px-2 py-1">Separation</span><?php endif; ?>
                        </td>
                        <td data-sort-val="<?= e(strtolower($linkedPat !== '' ? $linkedPat : $pi['source_name'])) ?>">
                            <?php if ($linkedPat !== ''): ?>
                            <div class="fw-semibold"><?= e($linkedPat) ?> <small class="text-muted fw-normal">(<?= e($linkedHosp ?: 'Pvt Hospital') ?>)</small></div>
                            <small class="text-muted">Donor: <?= e($pi['source_name']) ?> &bull; Kept in Stock</small>
                            <?php else: ?>
                            <div class="fw-semibold"><?= e($pi['source_name']) ?></div>
                            <small class="text-muted"><?= e($srcLbl) ?></small>
                            <?php endif; ?>
                        </td>
                        <td data-sort-val="<?= e(strtolower($piBg . ' ' . $pi['comp_short'])) ?>">
                            <?php if ($isPurchGrp): ?>
                                <div class="d-flex flex-wrap gap-1 align-items-center">
                                    <span class="badge bg-dark text-white px-2 py-1" style="font-size:0.86rem;"><?= (int)$pi['group_count'] ?> Bags</span>
                                    <?php foreach (($pi['group_comps'] ?? []) as $ck => $cntVal):
                                        [$cBg, $cComp] = explode('|', $ck);
                                    ?>
                                    <span class="badge rounded-pill border bg-light text-dark d-inline-flex align-items-center gap-1 px-2 py-1">
                                        <?= blood_group_badge($cBg) ?>
                                        <span class="fw-bold"><?= (int)$cntVal ?> <?= e($cComp) ?></span>
                                    </span>
                                    <?php endforeach; ?>
                                </div>
                                <?php if (!empty($pi['group_bags'])): ?>
                                <small class="text-muted d-block text-truncate" style="max-width:240px;" title="<?= e(implode(', ', $pi['group_bags'])) ?>"><?= e(implode(', ', array_slice($pi['group_bags'], 0, 6))) ?><?= count($pi['group_bags']) > 6 ? ' +' . (count($pi['group_bags']) - 6) . ' more' : '' ?></small>
                                <?php endif; ?>
                            <?php else: ?>
                                <?= blood_group_badge($piBg) ?> <span class="badge bg-light text-dark border"><?= e($pi['comp_short']) ?></span>
                                <?= $dispBagPi !== '' ? '<small class="text-muted ms-1">' . e($dispBagPi) . '</small>' : '' ?>
                            <?php endif; ?>
                        </td>
                        <td class="text-center bbms-no-print">
                            <div class="d-inline-flex justify-content-center flex-wrap gap-1">
                                <?php if ($linkedIssId > 0): ?>
                                <a href="<?= e(url('pages/issue_report.php?id=' . $linkedIssId)) ?>" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.72rem;" title="Open Cross Match Report & Bill"><i class="bi bi-file-earmark-medical me-1"></i>Report</a>
                                <a href="<?= e(url('pages/issue_bill.php?id=' . $linkedIssId)) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" style="font-size:0.72rem;" title="Open Bill"><i class="bi bi-receipt me-1"></i>Bill</a>
                                <?php elseif ($pi['donor_type'] === 'External Purchase'): ?>
                                <?php if ($matchedExp): ?>
                                <a href="<?= e(url('pages/purchase_bill.php?id=' . (int)$matchedExp['id'])) ?>" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.72rem;" title="Open Purchase Bill"><i class="bi bi-receipt me-1"></i>Bill</a>
                                <?php endif; ?>
                                <a href="<?= e(url('pages/party_ledger.php?mode=party&party=' . urlencode((string)$pi['source_name']))) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" style="font-size:0.72rem;" title="Open Party Khata"><i class="bi bi-journal-text me-1"></i>Khata</a>
                                <a href="<?= e(url('pages/inventory.php' . ($isPurchGrp ? '' : '?view=' . (int)$pi['id']))) ?>" class="btn btn-sm btn-outline-secondary py-0 px-1" style="font-size:0.72rem;" title="View Stock"><i class="bi bi-box-arrow-up-right"></i></a>
                                <?php elseif ($act['is_sep']): ?>
                                <a href="<?= e(url('pages/separation_only.php')) ?>" class="btn btn-sm btn-outline-warning text-dark py-0 px-2" style="font-size:0.72rem;" title="Open Separation Only"><i class="bi bi-layers-half me-1"></i>Details</a>
                                <a href="<?= e(url('pages/inventory.php?view=' . (int)$pi['id'])) ?>" class="btn btn-sm btn-outline-secondary py-0 px-1" style="font-size:0.72rem;" title="View Bag Details"><i class="bi bi-box-arrow-up-right"></i></a>
                                <?php else: ?>
                                <a href="<?= e(url('pages/inventory.php?view=' . (int)$pi['id'])) ?>" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.72rem;" title="Open Bag Report / Testing Details"><i class="bi bi-box-arrow-up-right me-1"></i>View Bag</a>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="text-end" data-sort-val="<?= e($pi['inventory_status']) ?>">
                            <div><?= status_badge($pi['inventory_status']) ?></div>
                            <?php if ($matchedExp): ?>
                            <div class="fw-bold <?= stripos((string)$matchedExp['payment_method'], 'Due') !== false ? 'text-primary' : 'text-danger' ?>" style="font-size:0.75rem;">
                                <?= (float)$matchedExp['amount'] > 0 ? '-' . format_money($matchedExp['amount']) : 'PKR 0.00' ?>
                                <span class="text-muted fw-normal">(<?= e($matchedExp['payment_method']) ?>)</span>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td class="text-center border-start text-muted small bbms-no-print">
                            <?php if ($dashCanMutateRow && $pi['donor_type'] === 'External Purchase'):
                                $cancelUnitIds = !empty($pi['group_unit_ids']) ? $pi['group_unit_ids'] : [(int)$pi['id']];
                                $cancelCnt = count($cancelUnitIds);
                            ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('Cancel this Stock In entry (<?= $cancelCnt ?> bag(s))?\nBags will be removed from Stock and linked Khata/Expense entry will be cancelled.');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="cancel_stock_in_purchase">
                                <input type="hidden" name="unit_ids" value="<?= e(implode(',', $cancelUnitIds)) ?>">
                                <input type="hidden" name="expense_id" value="<?= (int)($matchedExp['id'] ?? 0) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2 text-nowrap" style="font-size:0.72rem;" title="Cancel &amp; Remove Stock In Entry"><i class="bi bi-arrow-counterclockwise me-1"></i>Return / Cancel</button>
                            </form>
                            <?php else: ?>
                            —
                            <?php endif; ?>
                        </td>
                        <td class="small text-muted text-nowrap"><?= e($pi['staff_name'] ?? '—') ?></td>
                    </tr>
                    <?php elseif ($act['kind'] === 'expense'):
                            $ex = $act['row'];
                            $isDailyExp = (($ex['category'] ?? '') === 'Daily Expense');
                            $isDueExp = stripos((string)$ex['payment_method'], 'Due') !== false;
                            $searchStr = strtolower('expense ' . $ex['expense_code'] . ' ' . $ex['category'] . ' ' . ($ex['vendor_name'] ?? '') . ' ' . ($ex['description'] ?? '') . ' ' . date('h:i A', $ts));
                    ?>
                    <tr class="dash-act-row" data-act-cat="<?= $isDueExp ? 'exp due' : 'exp' ?>" data-search="<?= e($searchStr) ?>">
                        <td class="text-muted fw-semibold dash-row-num"><?= $actSerial ?></td>
                        <td class="text-nowrap" data-sort-val="<?= $ts ?>"><?= e(date('h:i A', $ts)) ?></td>
                        <td data-sort-val="Expense">
                            <span class="badge <?= $isDailyExp ? 'bg-warning text-dark' : 'bg-secondary' ?> fw-bold px-2 py-2" style="font-size:0.82rem;"><?= $isDailyExp ? 'Daily Exp' : 'Expense' ?></span>
                        </td>
                        <td>
                            <div class="fw-semibold"><?= e($ex['vendor_name'] ?: $ex['category']) ?></div>
                            <small class="text-muted"><?= e($ex['expense_code']) ?> &bull; <?= e($ex['staff_name'] ?? 'Staff') ?></small>
                        </td>
                        <td><small><?= e($ex['description']) ?></small></td>
                        <td class="text-center text-muted small bbms-no-print">—</td>
                        <td class="text-end fw-bold <?= $isDueExp ? 'text-primary' : 'text-danger' ?>" data-sort-val="<?= e(number_format((float)$ex['amount'], 2, '.', '')) ?>">
                            -<?= format_money($ex['amount']) ?>
                            <div class="text-muted fw-normal" style="font-size:0.68rem;"><?= e($ex['payment_method']) ?></div>
                        </td>
                        <td class="text-center border-start bbms-no-print">
                            <?php if ($dashCanMutateRow && $isDailyExp): ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('Remove this daily expense?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="void_daily_expense">
                                <input type="hidden" name="expense_id" value="<?= (int)$ex['id'] ?>">
                                <input type="hidden" name="progress_date" value="<?= e($progressDate) ?>">
                                <input type="hidden" name="prog_scope" value="<?= e($progScope) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" title="Remove Expense"><i class="bi bi-x"></i></button>
                            </form>
                            <?php else: ?>
                            <span class="text-muted small">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="small text-muted text-nowrap"><?= e($ex['staff_name'] ?? '—') ?></td>
                    </tr>
                    <?php elseif ($act['kind'] === 'receipt'):
                            $py = $act['row'];
                            $isRefPy = !empty($py['is_refund']);
                            $pParty = (string)($py['patient_name'] ?: ($py['hospital_name'] ?: 'Party'));
                            $searchStr = strtolower('due receive receipt ' . $py['receipt_number'] . ' ' . $pParty . ' ' . ($py['notes'] ?? '') . ' ' . date('h:i A', $ts));
                    ?>
                    <tr class="dash-act-row" data-act-cat="due" data-search="<?= e($searchStr) ?>">
                        <td class="text-muted fw-semibold dash-row-num"><?= $actSerial ?></td>
                        <td class="text-nowrap" data-sort-val="<?= $ts ?>"><?= e(date('h:i A', $ts)) ?></td>
                        <td data-sort-val="Due Receive">
                            <span class="badge <?= $isRefPy ? 'bg-danger' : 'bg-success' ?> text-white fw-bold px-2 py-2" style="font-size:0.82rem;"><?= $isRefPy ? 'Refund' : 'Due Receive' ?></span>
                        </td>
                        <td>
                            <div class="fw-semibold"><?= e($pParty) ?></div>
                            <small class="text-muted"><?= e($py['receipt_number']) ?><?= !empty($py['invoice_number']) ? ' &bull; ' . e($py['invoice_number']) : '' ?></small>
                        </td>
                        <td><small><?= e($py['payment_type']) ?> (<?= e($py['payment_method']) ?>)</small></td>
                        <td class="text-center text-muted small bbms-no-print">—</td>
                        <td class="text-end fw-bold <?= $isRefPy ? 'text-danger' : 'text-success' ?>"><?= ($isRefPy ? '-' : '+') . format_money($py['amount']) ?></td>
                        <td class="text-center border-start text-muted small bbms-no-print">—</td>
                        <td class="small text-muted text-nowrap"><?= e($py['staff_name'] ?? '—') ?></td>
                    </tr>
                    <?php elseif ($act['kind'] === 'sep_order'):
                            $sp = $act['row'];
                            $spIssId = (int)($sp['issue_id'] ?? 0);
                            $spMeta = $spIssId > 0 ? ($dashSepIssueMeta[$spIssId] ?? null) : null;
                            $issComps = trim((string)($sp['issued_components'] ?? ''));
                            $resComps = trim((string)($sp['reserved_components'] ?? ''));
                            $compSummary = [];
                            if ($issComps !== '') $compSummary[] = 'Issued: ' . $issComps;
                            if ($resComps !== '') $compSummary[] = 'Reserved (+Stock): ' . $resComps;
                            $bgLbl = !empty($sp['blood_group']) ? format_blood_group($sp['blood_group']) : 'General';
                            $amtTot = $spMeta ? (float)$spMeta['total_amount'] : (float)$sp['fee_amount'];
                            $amtBal = $spMeta ? (float)$spMeta['balance_amount'] : (stripos((string)$sp['payment_method'], 'Due') !== false ? (float)$sp['fee_amount'] : 0.0);
                            $searchStr = strtolower('separation ' . $sp['sep_code'] . ' ' . $sp['hospital_name'] . ' ' . ($sp['blood_group'] ?? '') . ' ' . $issComps . ' ' . $resComps . ' ' . date('h:i A', $ts));
                    ?>
                    <tr class="dash-act-row" data-act-cat="sep" data-search="<?= e($searchStr) ?>">
                        <td class="text-muted fw-semibold dash-row-num"><?= $actSerial ?></td>
                        <td class="text-nowrap" data-sort-val="<?= $ts ?>"><?= e(date('h:i A', $ts)) ?></td>
                        <td data-sort-val="Separation Only"><span class="badge bg-warning text-dark fw-bold px-2 py-2" style="font-size:0.82rem;">Separation Only</span></td>
                        <td data-sort-val="<?= e(strtolower($sp['hospital_name'])) ?>">
                            <div class="fw-semibold"><?= e($sp['hospital_name']) ?></div>
                            <small class="text-muted"><?= e($sp['sep_code']) ?><?= !empty($spMeta['voucher_number']) ? ' &bull; ' . e($spMeta['voucher_number']) : '' ?></small>
                        </td>
                        <td><?= (int)$sp['quantity'] ?> Bag(s) (<?= e($bgLbl) ?>) &bull; <small><?= e(implode(' | ', $compSummary) ?: 'Separation') ?></small></td>
                        <td class="text-center bbms-no-print">
                            <div class="d-inline-flex justify-content-center gap-1">
                                <?php if ($spIssId > 0): ?>
                                <a href="<?= e(url('pages/issue_bill.php?id=' . $spIssId)) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" style="font-size:0.72rem;"><i class="bi bi-receipt me-1"></i>Bill</a>
                                <?php endif; ?>
                                <a href="<?= e(url('pages/separation_only.php')) ?>" class="btn btn-sm btn-outline-dark py-0 px-2" style="font-size:0.72rem;"><i class="bi bi-layers-half me-1"></i>Open</a>
                            </div>
                        </td>
                        <td class="text-end fw-bold" data-sort-val="<?= e(number_format($amtTot, 2, '.', '')) ?>">
                            <?php if ($amtBal > 0.009 && $amtBal >= $amtTot - 0.009): ?>
                                <div class="text-danger fw-bold" style="font-size:0.9rem;">Due <?= format_money($amtBal) ?></div>
                            <?php else: ?>
                                <div class="<?= $amtBal > 0.009 ? 'text-primary' : 'text-success' ?>" style="font-size:0.9rem;"><?= format_money($amtTot) ?></div>
                                <?php if ($amtBal > 0.009): ?>
                                    <div class="text-danger fw-semibold" style="font-size:0.68rem;">Due <?= format_money($amtBal) ?></div>
                                <?php else: ?>
                                    <div class="text-muted fw-normal" style="font-size:0.68rem;"><?= e($sp['payment_method']) ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td class="text-center border-start text-muted small bbms-no-print">
                            <a href="<?= e(url('pages/party_ledger.php?mode=party&party=' . urlencode((string)$sp['hospital_name']))) ?>" class="btn btn-sm btn-outline-dark py-0 px-2 text-nowrap" style="font-size:0.72rem;" title="Edit in Party Khata"><i class="bi bi-pencil-square me-1"></i>Edit</a>
                        </td>
                        <td class="small text-muted text-nowrap"><?= e($sp['operator_name'] ?? $sp['staff_name'] ?? '—') ?></td>
                    </tr>
                    <?php elseif ($act['kind'] === 'consumable'):
                            $cm = $act['row'];
                            $cmQty = (int)($cm['qty_change'] ?? 0);
                            $cmSign = $cmQty > 0 ? '+' : '';
                            $cmUnit = trim((string)($cm['unit_label'] ?? 'Bags')) ?: 'Bags';
                            $cmCat = ($cmQty > 0) ? 'in' : 'out';
                            $searchStr = strtolower('consumable ' . ($cm['item_name'] ?? '') . ' ' . ($cm['movement_type'] ?? '') . ' ' . ($cm['notes'] ?? '') . ' ' . date('h:i A', $ts));
                    ?>
                    <tr class="dash-act-row" data-act-cat="<?= e($cmCat) ?>" data-search="<?= e($searchStr) ?>">
                        <td class="text-muted fw-semibold dash-row-num"><?= $actSerial ?></td>
                        <td class="text-nowrap" data-sort-val="<?= $ts ?>"><?= e(date('h:i A', $ts)) ?></td>
                        <td data-sort-val="Consumable"><span class="badge bg-secondary text-white fw-bold px-2 py-2" style="font-size:0.82rem;">Consumable</span></td>
                        <td data-sort-val="<?= e(strtolower((string)($cm['item_name'] ?? ''))) ?>">
                            <div class="fw-semibold"><?= e($cm['item_name'] ?? 'Consumable') ?></div>
                            <?php if (!empty($cm['notes'])): ?><small class="text-muted"><?= e($cm['notes']) ?></small><?php endif; ?>
                        </td>
                        <td><?= $cmSign . $cmQty ?> <?= e($cmUnit) ?> <small class="text-muted">(After: <?= (int)($cm['qty_after'] ?? 0) ?>)</small></td>
                        <td class="text-center bbms-no-print">
                            <a href="<?= e(url('pages/consumables.php')) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:0.72rem;"><i class="bi bi-box2-heart me-1"></i>Items</a>
                        </td>
                        <td class="text-end fw-semibold text-muted"><?= e($cm['movement_type'] ?? 'Used') ?></td>
                        <td class="text-center border-start bbms-no-print">
                            <?php if ($dashCanMutateRow && has_any_perm(['inventory.create', 'inventory.view', 'dashboard.view'])): ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('Reverse &amp; delete this consumable entry? Stock quantity will be restored.');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="reverse_consumable_movement">
                                <input type="hidden" name="movement_id" value="<?= (int)$cm['id'] ?>">
                                <input type="hidden" name="progress_date" value="<?= e($progressDate) ?>">
                                <input type="hidden" name="prog_scope" value="<?= e($progScope) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 text-nowrap" style="font-size:0.72rem;"><i class="bi bi-arrow-counterclockwise me-1"></i>Reverse</button>
                            </form>
                            <?php else: ?>
                            <span class="text-muted small">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="small text-muted text-nowrap"><?= e($cm['staff_name'] ?? '—') ?></td>
                    </tr>
                    <?php elseif ($act['kind'] === 'expired_watch'):
                            $ew = $act['row'];
                    ?>
                    <tr class="dash-act-row table-danger bg-opacity-10" data-act-cat="discard" data-search="<?= e(strtolower('expired watch ' . implode(' ', $ew['bags'] ?? []))) ?>">
                        <td class="text-muted fw-semibold dash-row-num"><?= $actSerial ?></td>
                        <td class="text-nowrap" data-sort-val="<?= $ts ?>">Expiry Date</td>
                        <td data-sort-val="Expired"><span class="badge bg-danger text-white fw-bold px-2 py-2" style="font-size:0.82rem;">Expired Alert</span></td>
                        <td>
                            <div class="fw-bold text-danger"><?= (int)$ew['count'] ?> Bag(s) Reached Expiry (<?= e(format_date($ew['expiry_date'])) ?>)</div>
                            <small class="text-muted">Needs permission: Extend Expiry or Discard</small>
                        </td>
                        <td>
                            <div class="d-flex flex-wrap gap-1 align-items-center">
                                <?php foreach (($ew['groups'] ?? []) as $ek => $ec):
                                    [$eBg, $eComp] = explode('|', $ek);
                                ?>
                                <span class="badge rounded-pill border bg-light text-dark d-inline-flex align-items-center gap-1 px-2 py-1">
                                    <?= blood_group_badge($eBg) ?>
                                    <span class="fw-bold"><?= (int)$ec ?> <?= e($eComp) ?></span>
                                </span>
                                <?php endforeach; ?>
                            </div>
                        </td>
                        <td class="text-center bbms-no-print">
                            <a href="<?= e(url('pages/inventory.php?expiring=expired&sort=fefo')) ?>" class="btn btn-sm btn-danger py-0 px-2 fw-semibold" style="font-size:0.72rem;"><i class="bi bi-hourglass-split me-1"></i>Review</a>
                        </td>
                        <td class="text-end fw-bold text-danger">Action Needed</td>
                        <td class="text-center border-start bbms-no-print">
                            <a href="<?= e(url('pages/inventory.php?expiring=expired&sort=fefo')) ?>" class="btn btn-sm btn-outline-danger py-0 px-2 text-nowrap" style="font-size:0.72rem;"><i class="bi bi-sliders me-1"></i>Extend / Discard</a>
                        </td>
                        <td class="small text-muted text-nowrap">System</td>
                    </tr>
                    <?php endif; endforeach;
                    if (empty($activityTimeline)): ?>
                    <tr><td colspan="9" class="text-center text-muted py-3">No working entries recorded on <?= e(format_date($progressDate)) ?>.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Daily Expense Quick Add (Right below Working Entries, above Stock/Cash Summary) -->
        <div class="border border-warning border-2 rounded p-2 px-3 bg-warning-subtle mb-3 bbms-no-print" id="dashDailyExpenseBox">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="small fw-bold text-dark"><i class="bi bi-cash-coin text-warning me-1"></i>Daily Expense (روزمرہ خرچہ — Deducted from Cash)</span>
                <span class="badge bg-danger-subtle text-danger"><?= format_money($dashDailyExpTotal) ?></span>
            </div>
            <form method="post" class="row g-2 align-items-end">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_daily_expense">
                <input type="hidden" name="progress_date" value="<?= e($progressDate) ?>">
                <input type="hidden" name="prog_scope" value="<?= e($progScope) ?>">
                <div class="col-12 col-md-6">
                    <input type="text" name="expense_desc" class="form-control form-control-sm" placeholder="Expense Item / Description (e.g. Tea, Ballpoints, Petrol) *" required>
                </div>
                <div class="col-6 col-md-3">
                    <input type="number" step="0.01" min="1" name="expense_amount" class="form-control form-control-sm" placeholder="Amount (PKR) *" required>
                </div>
                <div class="col-6 col-md-3">
                    <button type="submit" class="btn btn-sm btn-warning text-dark fw-semibold w-100"><i class="bi bi-dash-circle me-1"></i>Deduct Expense</button>
                </div>
            </form>
        </div>

        <!-- 5 Summary Totals Below Daily Expense (Symmetrical & Mobile-Safe) -->
        <div class="row g-2 mb-2" id="dashSummaryCardsRow">
            <div class="col-6 col-md">
                <div class="border border-primary-subtle rounded p-2 bg-light-subtle h-100 d-flex flex-column justify-content-between">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-1">
                        <span class="badge bg-primary text-white fw-bold px-2 py-1" style="font-size:0.7rem;">Stock In</span>
                        <button type="button" class="btn btn-sm btn-outline-primary fw-bold px-2 py-0 text-nowrap dash-prog-filter-btn" id="dashCardStockInBtn" data-act-jump="in" style="font-size:0.78rem;" title="Show Stock In bags above">
                            <?= (int)($progTotals['bags_in'] ?? 0) ?> Bags
                        </button>
                    </div>
                    <div class="text-muted mt-1" style="font-size:0.68rem;">Buy: <?= (int)($progTotals['bags_in_purchased'] ?? 0) ?> &bull; Donor: <?= max(0, (int)($progTotals['bags_in_donated'] ?? 0) - (int)($progTotals['bags_in_separation'] ?? 0)) ?> &bull; Sep: <?= (int)($progTotals['bags_in_separation'] ?? 0) ?></div>
                </div>
            </div>
            <div class="col-6 col-md">
                <div class="border border-danger-subtle rounded p-2 bg-light-subtle h-100 d-flex flex-column justify-content-between">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-1">
                        <span class="badge bg-danger text-white fw-bold px-2 py-1" style="font-size:0.7rem;">Stock Out</span>
                        <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-2 py-0 text-nowrap dash-prog-filter-btn" id="dashCardStockOutBtn" data-act-jump="out" style="font-size:0.78rem;" title="Show Stock Out / Issued bags above">
                            <?= (int)($progTotals['bags_out'] ?? 0) ?> Bags
                        </button>
                    </div>
                    <div class="text-muted mt-1" style="font-size:0.68rem;"><?= (int)($progTotals['out_tx_count'] ?? 0) ?> Issue / Sale Bills</div>
                </div>
            </div>
            <div class="col-6 col-md">
                <div class="border border-info-subtle rounded p-2 bg-light-subtle h-100 d-flex flex-column justify-content-between">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-1">
                        <span class="badge bg-info text-dark fw-bold px-2 py-1" style="font-size:0.7rem;">Online / Bank</span>
                        <a href="<?= e(url('pages/simple_reports.php?tab=cash&from=' . urlencode($progressDate) . '&to=' . urlencode($progressDate))) ?>" id="dashCardCashInBtn" class="btn btn-sm btn-outline-info text-dark fw-bold px-2 py-0 text-nowrap" style="font-size:0.78rem;" title="View Online / Bank Receipts">
                            <?= format_money($progTotals['bank_in'] ?? 0) ?>
                        </a>
                    </div>
                    <div class="text-muted mt-1" style="font-size:0.68rem;">Bank / Online Received</div>
                </div>
            </div>
            <div class="col-6 col-md">
                <div class="border border-danger-subtle rounded p-2 bg-danger-subtle bg-opacity-10 h-100 d-flex flex-column justify-content-between">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-1">
                        <span class="badge bg-danger text-white fw-bold px-2 py-1" style="font-size:0.7rem;">Due Amount</span>
                        <a href="<?= e(url('pages/simple_reports.php?tab=due')) ?>" class="btn btn-sm btn-outline-danger text-danger fw-bold px-2 py-0 text-nowrap" style="font-size:0.78rem;" title="View Due Payments (Recv &amp; Pay)">
                            <?= format_money((float)($progTotals['receivable_due'] ?? 0) + (float)($progTotals['payable_due'] ?? 0)) ?>
                        </a>
                    </div>
                    <div class="text-danger mt-1 fw-semibold" style="font-size:0.68rem;">Recv: <?= format_money($progTotals['receivable_due'] ?? 0) ?> &bull; Pay: <?= format_money($progTotals['payable_due'] ?? 0) ?></div>
                </div>
            </div>
            <div class="col-12 col-md">
                <div class="border border-success-subtle rounded p-2 bg-light-subtle h-100 d-flex flex-column justify-content-between">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-1">
                        <span class="badge bg-success text-white fw-bold px-2 py-1" style="font-size:0.7rem;">Cash in Hand</span>
                        <a href="<?= e(url('pages/simple_reports.php?tab=cash&from=' . urlencode($progressDate) . '&to=' . urlencode($progressDate))) ?>" id="dashCardDueHandoverBtn" class="btn btn-sm btn-outline-success fw-bold px-2 py-0 text-nowrap" style="font-size:0.78rem;" title="Total Cash in Hand (After Expense)">
                            <?= format_money($progTotals['net_cash_hand'] ?? 0) ?>
                        </a>
                    </div>
                    <div class="text-muted mt-1" style="font-size:0.68rem;">Cash In: <?= format_money($progTotals['cash_in'] ?? 0) ?> &bull; Exp: <?= format_money($progTotals['cash_out'] ?? 0) ?></div>
                </div>
            </div>
        </div>

        <?php
        $dashOwnerRows = db_fetch_all(
            "SELECT * FROM owner_cash_handovers WHERE handover_date = ? AND status = 'Deposited' ORDER BY id ASC",
            [$progressDate],
            's'
        );
        $dashOwnerCashTotal = 0.0;
        $dashOwnerBankTotal = 0.0;
        foreach ($dashOwnerRows as $dor) {
            if (strtolower((string)($dor['payment_mode'] ?? 'Cash')) === 'cash') {
                $dashOwnerCashTotal += (float)$dor['amount'];
            } else {
                $dashOwnerBankTotal += (float)$dor['amount'];
            }
        }
        $dashNetCashAfterOwner = round((float)($progTotals['net_cash_hand'] ?? 0) - $dashOwnerCashTotal, 2);
        ?>
        <!-- Owner Receiving Card (Right below Cash in Hand) -->
        <div class="border border-primary-subtle rounded p-2 px-3 bg-primary-subtle bg-opacity-10 mb-3 bbms-no-print" id="dashOwnerReceivingBox">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                <span class="small fw-bold text-primary">
                    <i class="bi bi-person-check-fill me-1"></i>Owner Cash / Bank Receiving (اونر کی وصولی درج کریں)
                </span>
                <div class="d-flex align-items-center flex-wrap gap-2 small">
                    <?php if ($dashOwnerCashTotal > 0 || $dashOwnerBankTotal > 0): ?>
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle">
                        Owner Recv: <?= format_money($dashOwnerCashTotal) ?><?= $dashOwnerBankTotal > 0 ? ' + Bank ' . format_money($dashOwnerBankTotal) : '' ?>
                    </span>
                    <span class="badge <?= abs($dashNetCashAfterOwner) < 0.01 ? 'bg-success' : 'bg-warning text-dark' ?>">
                        After Owner: <?= format_money($dashNetCashAfterOwner) ?>
                    </span>
                    <?php else: ?>
                    <span class="badge bg-light text-dark border">Remaining Cash: <?= format_money($progTotals['net_cash_hand'] ?? 0) ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <?php if (!empty($dashOwnerRows)): ?>
            <div class="mb-2 d-flex flex-wrap gap-1">
                <?php foreach ($dashOwnerRows as $dor): ?>
                <span class="badge bg-white text-dark border fw-normal" style="font-size:0.72rem;">
                    <code><?= e($dor['handover_code']) ?></code> &bull; <?= e($dor['payment_mode']) ?>: <strong><?= format_money($dor['amount']) ?></strong><?= !empty($dor['notes']) ? ' (' . e($dor['notes']) . ')' : '' ?>
                </span>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <form method="post" class="row g-1 align-items-end">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="record_owner_cash_dash">
                <input type="hidden" name="progress_date" value="<?= e($progressDate) ?>">
                <input type="hidden" name="prog_scope" value="<?= e($progScope) ?>">
                <div class="col-4 col-sm-3">
                    <label class="form-label mb-0 text-muted" style="font-size:0.7rem;">Receiving Amt *</label>
                    <input type="number" step="0.01" min="0.01" name="amount" class="form-control form-control-sm" placeholder="e.g. 1000" required>
                </div>
                <div class="col-4 col-sm-2">
                    <label class="form-label mb-0 text-muted" style="font-size:0.7rem;">Date</label>
                    <input type="text" name="handover_date" data-pk-date="1" class="form-control form-control-sm" value="<?= e(date('d/m/Y', strtotime($progressDate))) ?>" required>
                </div>
                <div class="col-4 col-sm-2">
                    <label class="form-label mb-0 text-muted" style="font-size:0.7rem;">Mode</label>
                    <select name="payment_method" class="form-select form-select-sm" data-no-search="1">
                        <option value="Cash">Cash</option>
                        <option value="Bank Transfer">Bank Transfer</option>
                        <option value="Online">Online</option>
                    </select>
                </div>
                <div class="col-8 col-sm-3">
                    <label class="form-label mb-0 text-muted" style="font-size:0.7rem;">Note</label>
                    <input type="text" name="notes" class="form-control form-control-sm" placeholder="Optional">
                </div>
                <div class="col-4 col-sm-2 d-grid">
                    <button type="submit" class="btn btn-sm btn-primary fw-semibold">Save</button>
                </div>
            </form>
        </div>

        <?php if (false && has_perm('laboratory.view')): ?>
        <!-- Lab Sheet Summary Strip -->
        <div class="border rounded p-2 px-3 bg-light-subtle mb-3">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                <span class="small fw-bold text-dark"><i class="bi bi-clipboard2-pulse text-primary me-1"></i>Lab Sheet Summary (لیب رجسٹر)</span>
                <a href="<?= e(url($dashLabHref)) ?>" class="btn btn-sm btn-outline-primary py-0 px-2">Open / Add Lab Entry</a>
            </div>
            <div class="row g-2 text-center small">
                <div class="col-4 col-md-2"><div class="border rounded p-1 bg-white"><div class="text-muted" style="font-size:0.7rem;">Tests</div><strong><?= (int)($progLabTotals['entry_count'] ?? 0) ?></strong></div></div>
                <div class="col-4 col-md-2"><div class="border rounded p-1 bg-white"><div class="text-success" style="font-size:0.7rem;">Received</div><strong class="text-success"><?= format_money($progLabTotals['received_amount'] ?? 0) ?></strong></div></div>
                <div class="col-4 col-md-2"><div class="border rounded p-1 bg-white"><div class="text-primary" style="font-size:0.7rem;">Due (لینے)</div><strong class="text-primary"><?= format_money($progLabTotals['total_lenay_hain'] ?? 0) ?></strong></div></div>
                <div class="col-4 col-md-2"><div class="border rounded p-1 bg-white"><div class="text-danger" style="font-size:0.7rem;">Shares Due</div><strong class="text-danger"><?= format_money($progLabTotals['total_denay_hain'] ?? 0) ?></strong></div></div>
                <div class="col-4 col-md-2"><div class="border rounded p-1 bg-white"><div class="text-muted" style="font-size:0.7rem;">Lab Exp</div><strong class="text-danger"><?= format_money($progLabTotals['expense_paid'] ?? 0) ?></strong></div></div>
                <div class="col-4 col-md-2"><div class="border rounded p-1 bg-white border-success"><div class="text-success fw-semibold" style="font-size:0.7rem;">Lab Cash</div><strong><?= format_money($progLabTotals['final_amount'] ?? 0) ?></strong></div></div>
            </div>
        </div>
        <?php endif; ?>

        <?php if (false && $openShiftNow):
            $dashStaffUsers = db_fetch_all("SELECT id, username, full_name FROM users WHERE is_deleted = 0 AND status = 'active' ORDER BY full_name ASC");
            $dashCurUid = (int)current_user()['id'];
            $dashHandoverChoices = array_values(array_filter($dashStaffUsers, fn($su) => (int)$su['id'] !== $dashCurUid)) ?: $dashStaffUsers;
        ?>
        <!-- Close & Handover Active Shift (Directly on Home) -->
        <div class="border border-dark border-2 rounded p-2 px-3 bg-secondary-subtle mb-2 bbms-no-print">
            <div class="small fw-bold text-dark mb-1"><i class="bi bi-lock-fill text-danger me-1"></i>Lock, Close &amp; Handover Active Shift (<?= e($openShiftNow['staff_name']) ?> — <?= e(format_date((string)($openShiftNow['shift_date'] ?? $progressDate))) ?>)</div>
            <form method="post" class="row g-2 align-items-end" onsubmit="return confirm('Lock & close this shift, save handover, and log out?');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="close_shift">
                <input type="hidden" name="shift_id" value="<?= (int)$openShiftNow['id'] ?>">
                <div class="col-12 col-md-4">
                    <input type="text" name="handover_to" list="dashHandoverList" class="form-control form-control-sm" placeholder="Type or select receiver name *" required>
                    <datalist id="dashHandoverList">
                        <?php foreach ($dashHandoverChoices as $su): ?>
                        <option value="<?= e($su['full_name']) ?>"></option>
                        <?php endforeach; ?>
                        <option value="Doctor Sahib (Owner)"></option>
                    </datalist>
                </div>
                <div class="col-12 col-md-5">
                    <input type="text" name="handover_notes" class="form-control form-control-sm" placeholder="Optional handover note...">
                </div>
                <div class="col-12 col-md-3">
                    <button type="submit" class="btn btn-sm btn-dark w-100 fw-semibold"><i class="bi bi-lock-fill me-1"></i>Lock &amp; Handover</button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 pt-2 border-top small">
            <a href="<?= e(url('pages/simple_reports.php?tab=due')) ?>" class="text-decoration-none"><i class="bi bi-exclamation-circle text-warning me-1"></i>View Due Payments &amp; Sales Reports</a>
            <a href="<?= e(url('pages/daily_report.php?date=' . urlencode($progressDate))) ?>" class="text-muted text-decoration-none">Shift History &amp; Owner Cash Handover &rarr;</a>
        </div>
    </div>
</div>

<!-- DONORS BUTTON CHOICE MODAL (Find Donor vs Add Donor) -->
<div class="modal fade" id="dashDonorChoiceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold"><i class="bi bi-people-fill text-danger me-2"></i>Donor Options &mdash; <span id="dashDonorModalBgLabel" class="text-danger"></span></h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <p class="small text-muted mb-3">Choose whether you want to search registered donors for emergency contact or register/bleed a new donor for this blood group:</p>
                <div class="d-grid gap-2">
                    <?php if (has_perm('emergency_finder.view')): ?>
                    <a href="#" id="dashDonorGoFind" class="btn btn-outline-danger text-start p-3">
                        <div class="fw-bold"><i class="bi bi-search-heart me-2"></i>Find Donor (ڈونر تلاش کریں)</div>
                        <div class="small text-muted">Search active contactable donors on Emergency Donor &amp; Blood Finder</div>
                    </a>
                    <?php endif; ?>
                    <?php if (has_perm('donations.create')): ?>
                    <a href="#" id="dashDonorGoAdd" class="btn btn-blood text-start p-3">
                        <div class="fw-bold"><i class="bi bi-person-plus-fill me-2"></i>Add Donor (نیا ڈونر درج کریں)</div>
                        <div class="small text-white-50">Open Donor Entry (New Donor) to register or collect blood</div>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php
$extra_scripts = '<script>
window.addEventListener("pageshow", function(e){
    if (e.persisted) window.location.reload();
});
document.addEventListener("DOMContentLoaded", function(){
    const donorBgLabelEl = document.getElementById("dashDonorModalBgLabel");
    const donorFindEl = document.getElementById("dashDonorGoFind");
    const donorAddEl = document.getElementById("dashDonorGoAdd");
    document.querySelectorAll(".dash-donor-choice-btn").forEach(function(btn){
        btn.addEventListener("click", function(){
            if (donorBgLabelEl) donorBgLabelEl.textContent = btn.getAttribute("data-bg-label") || "";
            if (donorFindEl) donorFindEl.href = btn.getAttribute("data-find-url") || "#";
            if (donorAddEl) donorAddEl.href = btn.getAttribute("data-add-url") || "#";
        });
    });

    const btnsWrap = document.getElementById("dashActFilterBtns");
    const searchInp = document.getElementById("dashActSearch");
    let curCat = "all";
    function applyActFilter() {
        const q = (searchInp ? searchInp.value : "").trim().toLowerCase();
        let visNo = 1;
        document.querySelectorAll("#dashActivityTable tr.dash-act-row").forEach(function(tr){
            const cats = (tr.getAttribute("data-act-cat") || "").split(" ");
            const okCat = (curCat === "all") || cats.indexOf(curCat) !== -1;
            const okTxt = !q || (tr.getAttribute("data-search") || "").indexOf(q) !== -1;
            const show = okCat && okTxt;
            tr.style.display = show ? "" : "none";
            const numCell = tr.querySelector(".dash-row-num");
            if (numCell && show) numCell.textContent = visNo++;
        });
    }
    if (btnsWrap) {
        btnsWrap.querySelectorAll("[data-act-filter]").forEach(function(b){
            b.addEventListener("click", function(){
                curCat = b.getAttribute("data-act-filter") || "all";
                btnsWrap.querySelectorAll("[data-act-filter]").forEach(function(x){
                    x.classList.remove("active");
                });
                b.classList.add("active");
                applyActFilter();
            });
        });
    }
    document.querySelectorAll(".dash-prog-filter-btn").forEach(function(cardBtn){
        cardBtn.addEventListener("click", function(){
            const target = cardBtn.getAttribute("data-act-jump") || "all";
            const tabBtn = btnsWrap ? btnsWrap.querySelector("[data-act-filter=\"" + target + "\"]") : null;
            if (tabBtn) tabBtn.click();
            const tbl = document.getElementById("dashActivityTable");
            if (tbl) tbl.scrollIntoView({ behavior: "smooth", block: "nearest" });
        });
    });
    if (searchInp) searchInp.addEventListener("input", applyActFilter);
});
</script>';
?>

<?php else: ?>
<!-- FULL ERP & LABORATORY ANALYTICS DASHBOARD -->
<?php
$trendRows = db_fetch_all(
    "SELECT donation_date, COUNT(*) AS cnt FROM donations WHERE is_deleted = 0 AND status = 'Collected' AND donation_date >= DATE_SUB(CURDATE(), INTERVAL 13 DAY) GROUP BY donation_date ORDER BY donation_date ASC"
);
$trendMap = array_column($trendRows, 'cnt', 'donation_date');
$trendLabels = [];
$trendValues = [];
for ($i = 13; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-{$i} days"));
    $trendLabels[] = date('d M', strtotime($d));
    $trendValues[] = (int)($trendMap[$d] ?? 0);
}
$compDist = db_fetch_all(
    "SELECT bc.name, COUNT(bu.id) AS cnt FROM blood_components bc LEFT JOIN blood_units bu ON bu.component_id = bc.id AND bu.is_deleted = 0 AND bu.inventory_status = 'Available' AND bu.expiry_date >= CURDATE() WHERE bc.is_deleted = 0 AND bc.is_active = 1 GROUP BY bc.id, bc.name ORDER BY bc.id ASC"
);
?>
<div class="row g-3 mb-3">
    <div class="col-6 col-md-4 col-xl-2"><div class="bbms-stat-card"><div class="text-muted small">Available Units</div><div class="fs-3 fw-bold text-success"><?= (int)($invSummary['total_available'] ?? 0) ?></div><div class="small text-muted">WB: <?= (int)($invSummary['wb_units'] ?? 0) ?> &bull; RBC: <?= (int)($invSummary['prbc_units'] ?? 0) ?></div></div></div>
    <div class="col-6 col-md-4 col-xl-2"><div class="bbms-stat-card"><div class="text-muted small">Components Avail.</div><div class="fs-3 fw-bold text-primary"><?= (int)($invSummary['plt_units'] ?? 0) + (int)($invSummary['plasma_units'] ?? 0) + (int)($invSummary['cryo_units'] ?? 0) ?></div><div class="small text-muted">PLT: <?= (int)($invSummary['plt_units'] ?? 0) ?> &bull; PLS: <?= (int)($invSummary['plasma_units'] ?? 0) ?> &bull; CRY: <?= (int)($invSummary['cryo_units'] ?? 0) ?></div></div></div>
    <div class="col-6 col-md-4 col-xl-2"><div class="bbms-stat-card"><div class="text-muted small">Reserved / Quarantine</div><div class="fs-3 fw-bold text-info"><?= (int)($invSummary['reserved_units'] ?? 0) ?> <span class="fs-6 text-warning">/ <?= (int)($invSummary['quarantined_units'] ?? 0) ?></span></div><div class="small text-muted">Allocated vs On Hold</div></div></div>
    <div class="col-6 col-md-4 col-xl-2"><div class="bbms-stat-card"><div class="text-muted small">Expiring (<?= $expUrgentDays ?>d / <?= $expPrimaryDays ?>d)</div><div class="fs-3 fw-bold text-warning"><?= (int)($invSummary['exp_7_days'] ?? 0) ?> <span class="fs-6 text-muted">/ <?= (int)($invSummary['exp_30_days'] ?? 0) ?></span></div><div class="small text-danger">Expired: <?= (int)($invSummary['expired_units'] ?? 0) ?> &bull; Wastage: <?= $wastageTotal ?></div></div></div>
    <div class="col-6 col-md-4 col-xl-2"><div class="bbms-stat-card"><div class="text-muted small">Donations (Today/Mo)</div><div class="fs-3 fw-bold"><?= (int)($donStats['donations_today'] ?? 0) ?> <span class="fs-6 text-muted">/ <?= (int)($donStats['donations_month'] ?? 0) ?></span></div><div class="small text-muted">Donors: <?= (int)($donorStats['active_donors'] ?? 0) ?> Active / <?= (int)($donorStats['deferred_donors'] ?? 0) ?> Def</div></div></div>
    <div class="col-6 col-md-4 col-xl-2"><div class="bbms-stat-card"><div class="text-muted small">Requests &amp; Issued</div><div class="fs-3 fw-bold text-danger"><?= (int)($reqStats['pending_requests'] ?? 0) ?> <span class="fs-6 text-muted">pend</span></div><div class="small text-muted">Emerg: <?= (int)($reqStats['emergency_requests'] ?? 0) ?> &bull; Iss Today: <?= (int)($issueStats['issued_today'] ?? 0) ?> (Mo: <?= (int)($issueStats['issued_month'] ?? 0) ?>)</div></div></div>
</div>

<div class="bbms-card mb-3">
    <div class="bbms-card-header"><span><i class="bi bi-grid-3x3-gap text-danger me-2"></i>Blood Group Availability Grid</span><span class="small text-muted fw-normal">Configurable in Settings</span></div>
    <div class="p-3"><div class="row g-2">
        <?php foreach ($bgLookups as $bgItem):
            $bgCode = $bgItem['item_code'];
            $avail = (int)($bgMap[$bgCode]['available_qty'] ?? 0);
            $resv = (int)($bgMap[$bgCode]['reserved_qty'] ?? 0);
            $expSoon = (int)($bgMap[$bgCode]['expiring_soon'] ?? 0);
            $lowThresh = (int)($bgItem['meta']['low_threshold'] ?? setting('low_stock_default_threshold', 5));
            $critThresh = (int)($bgItem['meta']['critical_threshold'] ?? setting('critical_stock_default_threshold', 2));
            $levelClass = $avail <= $critThresh ? 'level-critical' : ($avail <= $lowThresh ? 'level-low' : '');
            $levelBadge = $avail <= $critThresh ? '<span class="badge bg-danger">Critical</span>' : ($avail <= $lowThresh ? '<span class="badge bg-warning text-dark">Low Stock</span>' : '<span class="badge bg-success-subtle text-success">Adequate</span>');
            $barPct = min(100, $lowThresh > 0 ? (int)round(($avail / ($lowThresh * 2)) * 100) : 100);
            $barColor = $avail <= $critThresh ? 'bg-danger' : ($avail <= $lowThresh ? 'bg-warning' : 'bg-success');
        ?>
        <div class="col-6 col-md-3"><div class="bbms-blood-tile <?= $levelClass ?>">
            <div class="d-flex justify-content-between align-items-center mb-2"><span class="fs-5 fw-bold text-danger"><?= e(format_blood_group($bgCode)) ?></span><?= $levelBadge ?></div>
            <div class="d-flex justify-content-between small mb-1"><span>Available: <strong class="fs-6"><?= $avail ?></strong></span><span class="text-muted">Reserved: <strong><?= $resv ?></strong></span></div>
            <div class="progress mb-2" style="height: 6px;"><div class="progress-bar <?= $barColor ?>" style="width: <?= max(5, $barPct) ?>%"></div></div>
            <div class="d-flex justify-content-between" style="font-size:0.75rem;"><span class="text-muted">Min: <?= $lowThresh ?></span><span class="<?= $expSoon > 0 ? 'text-warning fw-semibold' : 'text-muted' ?>">Exp <?= $expUrgentDays ?>d: <?= $expSoon ?></span></div>
        </div></div>
        <?php endforeach; ?>
    </div></div>
</div>

<div class="row g-3">
    <div class="col-lg-7"><div class="bbms-card h-100"><div class="bbms-card-header"><span><i class="bi bi-graph-up text-primary me-2"></i>14-Day Collection Trend</span></div><div class="p-3"><canvas id="collectionTrendChart" height="125"></canvas></div></div></div>
    <div class="col-lg-5"><div class="bbms-card h-100"><div class="bbms-card-header"><span><i class="bi bi-pie-chart text-danger me-2"></i>Available Stock by Component</span></div><div class="p-3"><canvas id="componentDistChart" height="160"></canvas></div></div></div>
</div>

<?php
$compLabelsJson = json_encode(array_column($compDist, 'name'));
$compCountsJson = json_encode(array_map('intval', array_column($compDist, 'cnt')));
$trendLabelsJson = json_encode($trendLabels);
$trendValuesJson = json_encode($trendValues);
$extra_scripts = '<script src="' . e(url('assets/vendor/chart.umd.min.js')) . '"></script>
<script>document.addEventListener("DOMContentLoaded",function(){const t=document.getElementById("collectionTrendChart");if(t&&window.Chart){new Chart(t,{type:"line",data:{labels:' . $trendLabelsJson . ',datasets:[{label:"Units Collected",data:' . $trendValuesJson . ',borderColor:"#c81e2b",backgroundColor:"rgba(200,30,43,0.12)",fill:true,tension:0.3}]},options:{responsive:true,plugins:{legend:{display:false}},scales:{y:{beginAtZero:true,ticks:{precision:0}}}}});}const c=document.getElementById("componentDistChart");if(c&&window.Chart){new Chart(c,{type:"doughnut",data:{labels:' . $compLabelsJson . ',datasets:[{data:' . $compCountsJson . ',backgroundColor:["#c81e2b","#0f1e36","#2563eb","#059669","#d97706","#7c3aed"]}]},options:{responsive:true,plugins:{legend:{position:"bottom"}}}});}});</script>';
?>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const wrap = document.getElementById('dashActTableWrap');
    const openBtn = document.getElementById('dashActExpandBtn');
    const closeBtn = document.getElementById('dashActExitFsBtn');
    if (!wrap || !openBtn) return;
    function setFs(on) {
        wrap.classList.toggle('dash-act-fullscreen', on);
        document.body.style.overflow = on ? 'hidden' : '';
    }
    openBtn.addEventListener('click', function () { setFs(!wrap.classList.contains('dash-act-fullscreen')); });
    if (closeBtn) closeBtn.addEventListener('click', function () { setFs(false); });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && wrap.classList.contains('dash-act-fullscreen')) setFs(false);
    });
});
</script>
<?php include __DIR__ . '/../includes/layout_end.php'; ?>
