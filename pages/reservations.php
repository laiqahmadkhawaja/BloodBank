<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('reservations.view');

// Auto-expire overdue active reservations cleanly
$expiredRes = db_fetch_all("SELECT id, blood_unit_id, request_id FROM blood_reservations WHERE status = 'Active' AND expires_at < NOW()");
if (!empty($expiredRes)) {
    db_begin();
    try {
        foreach ($expiredRes as $er) {
            $u = db_fetch_one("SELECT id, inventory_status, storage_location_id, testing_status, group_status, expiry_date, excursion_flag FROM blood_units WHERE id = ? FOR UPDATE", [(int)$er['blood_unit_id']], 'i');
            db_exec("UPDATE blood_reservations SET status='Expired', released_at=NOW(), release_reason='Reservation duration elapsed' WHERE id=?", [(int)$er['id']], 'i');
            if ($u && $u['inventory_status'] === 'Reserved') {
                $restoreStatus = ($u['testing_status'] === 'Approved' && $u['group_status'] === 'Confirmed' && $u['expiry_date'] >= date('Y-m-d') && !$u['excursion_flag']) ? 'Available' : 'Quarantine';
                db_exec("UPDATE blood_units SET inventory_status=?, is_reserved=0, reserved_for_request_id=NULL WHERE id=?", [$restoreStatus, (int)$u['id']], 'si');
                record_inventory_movement([
                    'blood_unit_id' => (int)$u['id'],
                    'from_status' => 'Reserved',
                    'to_status' => $restoreStatus,
                    'from_location_id' => $u['storage_location_id'],
                    'to_location_id' => $u['storage_location_id'],
                    'transaction_type' => 'Reservation release',
                    'reference_type' => 'reservation_expiry',
                    'reference_id' => (int)$er['id'],
                    'reason' => 'Reservation expired automatically',
                ]);
            }
        }
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
    }
}

$defaultHours = max(1, (int)setting('reservation_default_hours', 24));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'reserve_unit') {
        require_perm('reservations.create');
        $reqId = (int)($_POST['request_id'] ?? 0);
        $unitId = (int)($_POST['blood_unit_id'] ?? 0);
        $hours = max(1, (int)($_POST['duration_hours'] ?? $defaultHours));

        $req = db_fetch_one("SELECT * FROM blood_requests WHERE id = ? AND is_deleted = 0", [$reqId], 'i');
        if (!$req || !in_array($req['status'], ['Approved', 'Partially Fulfilled'], true)) {
            set_flash('danger', 'Request must be Approved before reserving blood units.');
            redirect('pages/reservations.php');
        }

        db_begin();
        try {
            $unit = db_fetch_one("SELECT * FROM blood_units WHERE id = ? AND is_deleted = 0 FOR UPDATE", [$unitId], 'i');
            if (!$unit || $unit['inventory_status'] !== 'Available' || $unit['is_reserved'] || $unit['testing_status'] !== 'Approved' || $unit['group_status'] !== 'Confirmed' || $unit['is_quarantined'] || $unit['excursion_flag'] || $unit['expiry_date'] < date('Y-m-d')) {
                throw new RuntimeException('Selected blood unit is not Available or failed safety checks.');
            }
            $resCode = next_document_number('reservation');
            $expiresAt = date('Y-m-d H:i:s', time() + ($hours * 3600));
            $uid = (int)current_user()['id'];

            $resId = db_insert(
                "INSERT INTO blood_reservations (reservation_code, request_id, patient_id, blood_unit_id, component_id, quantity, reserved_at, reserved_by, expires_at, status)
                 VALUES (?, ?, ?, ?, ?, 1, NOW(), ?, ?, 'Active')",
                [$resCode, $reqId, (int)$req['patient_id'], $unitId, (int)$unit['component_id'], $uid, $expiresAt]
            );
            db_exec("UPDATE blood_units SET inventory_status='Reserved', is_reserved=1, reserved_for_request_id=? WHERE id=?", [$reqId, $unitId], 'ii');
            record_inventory_movement([
                'blood_unit_id' => $unitId,
                'from_status' => 'Available',
                'to_status' => 'Reserved',
                'from_location_id' => $unit['storage_location_id'],
                'to_location_id' => $unit['storage_location_id'],
                'transaction_type' => 'Reservation',
                'reference_type' => 'reservation',
                'reference_id' => $resId,
                'reference_code' => $resCode,
                'reason' => "Reserved for Request {$req['request_code']}",
            ]);
            audit_log('UNIT_RESERVED', 'reservations', $resId, $resCode, null, ['request' => $req['request_code'], 'unit' => $unit['barcode']]);
            db_commit();
            set_flash('success', "Unit {$unit['barcode']} reserved ({$resCode}) until " . format_datetime($expiresAt));
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/reservations.php?request_id=' . $reqId);
    } elseif ($action === 'release_reservation') {
        require_perm('reservations.reject');
        $resId = (int)($_POST['reservation_id'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? 'Released by staff'));
        db_begin();
        try {
            $rs = db_fetch_one("SELECT * FROM blood_reservations WHERE id = ? AND status = 'Active' FOR UPDATE", [$resId], 'i');
            if (!$rs) {
                throw new RuntimeException('Active reservation not found.');
            }
            $u = db_fetch_one("SELECT * FROM blood_units WHERE id = ? FOR UPDATE", [(int)$rs['blood_unit_id']], 'i');
            $uid = (int)current_user()['id'];
            db_exec("UPDATE blood_reservations SET status='Released', released_by=?, released_at=NOW(), release_reason=? WHERE id=?", [$uid, $reason, $resId], 'isi');
            $restoreStatus = ($u && $u['testing_status'] === 'Approved' && $u['group_status'] === 'Confirmed' && $u['expiry_date'] >= date('Y-m-d') && !$u['excursion_flag']) ? 'Available' : 'Quarantine';
            db_exec("UPDATE blood_units SET inventory_status=?, is_reserved=0, reserved_for_request_id=NULL WHERE id=?", [$restoreStatus, (int)$rs['blood_unit_id']], 'si');
            record_inventory_movement([
                'blood_unit_id' => (int)$rs['blood_unit_id'],
                'from_status' => 'Reserved',
                'to_status' => $restoreStatus,
                'from_location_id' => $u['storage_location_id'] ?? null,
                'to_location_id' => $u['storage_location_id'] ?? null,
                'transaction_type' => 'Reservation release',
                'reference_type' => 'reservation_release',
                'reference_id' => $resId,
                'reference_code' => $rs['reservation_code'],
                'reason' => $reason,
            ]);
            audit_log('RESERVATION_RELEASED', 'reservations', $resId, $rs['reservation_code'], null, null, $reason);
            db_commit();
            set_flash('info', "Reservation {$rs['reservation_code']} released back to {$restoreStatus}.");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/reservations.php');
    }
}

$reqFilter = (int)($_GET['request_id'] ?? 0);
$activeRequests = db_fetch_all(
    "SELECT br.id, br.request_code, br.blood_group, br.units_requested, br.units_fulfilled, p.full_name AS patient_name, bc.short_code
     FROM blood_requests br INNER JOIN patients p ON p.id = br.patient_id INNER JOIN blood_components bc ON bc.id = br.component_id
     WHERE br.is_deleted = 0 AND br.status IN ('Approved','Partially Fulfilled') ORDER BY FIELD(br.priority,'Emergency','Urgent','Routine'), br.id DESC"
);
$availUnits = db_fetch_all(
    "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.expiry_date, bc.short_code
     FROM blood_units bu INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0 AND bu.inventory_status = 'Available' AND bu.is_reserved = 0
       AND bu.testing_status = 'Approved' AND bu.group_status = 'Confirmed'
       AND bu.is_quarantined = 0 AND bu.excursion_flag = 0 AND bu.expiry_date >= CURDATE()
     ORDER BY bu.expiry_date ASC LIMIT 200"
);

$reservations = db_fetch_all(
    "SELECT res.*, br.request_code, p.full_name AS patient_name, bu.barcode, bu.confirmed_blood_group, bc.short_code, u.full_name AS reserver_name
     FROM blood_reservations res
     INNER JOIN blood_requests br ON br.id = res.request_id
     INNER JOIN patients p ON p.id = res.patient_id
     INNER JOIN blood_units bu ON bu.id = res.blood_unit_id
     INNER JOIN blood_components bc ON bc.id = res.component_id
     LEFT JOIN users u ON u.id = res.reserved_by
     " . ($reqFilter > 0 ? "WHERE res.request_id = " . $reqFilter : "") . "
     ORDER BY FIELD(res.status,'Active','Fulfilled','Released','Expired','Cancelled'), res.id DESC LIMIT 50"
);

$page_title = 'Unit Reservations & Allocation';
$page_subtitle = 'Lock specific FEFO blood units for approved requests with configurable expiry timers';
$breadcrumbs = [['label' => 'Inventory'], ['label' => 'Reservations']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <?php if (has_perm('reservations.create')): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Reserve Available Unit</h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reserve_unit">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Approved Request *</label>
                    <select name="request_id" class="form-select form-select-sm" required>
                        <option value="">-- Select Request --</option>
                        <?php foreach ($activeRequests as $ar): ?>
                        <option value="<?= (int)$ar['id'] ?>" <?= (int)$ar['id'] === $reqFilter ? 'selected' : '' ?>>
                            <?= e($ar['request_code']) ?> — <?= e($ar['patient_name']) ?> (<?= e($ar['blood_group']) ?> <?= e($ar['short_code']) ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Available Unit (FEFO Order) *</label>
                    <input type="text" class="form-control form-control-sm mb-1" placeholder="Filter barcode..." data-filter-select="resUnitSelect">
                    <select name="blood_unit_id" id="resUnitSelect" class="form-select form-select-sm" required>
                        <option value="">-- Select Available Unit --</option>
                        <?php foreach ($availUnits as $au): ?>
                        <option value="<?= (int)$au['id'] ?>"><?= e($au['barcode']) ?> [<?= e($au['confirmed_blood_group']) ?> <?= e($au['short_code']) ?>] Exp <?= format_date($au['expiry_date']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Reservation Duration (Hours)</label>
                    <input type="number" name="duration_hours" class="form-control form-control-sm" value="<?= $defaultHours ?>" min="1" max="168">
                </div>
                <button type="submit" class="btn btn-sm btn-blood w-100">Reserve Blood Unit</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="col-lg-<?= has_perm('reservations.create') ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header"><span>Reservations Log</span></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead><tr><th>Reservation #</th><th>Request / Patient</th><th>Unit</th><th>Expires At</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php if (empty($reservations)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No reservations found.</td></tr>
                    <?php else: foreach ($reservations as $rs):
                        $expSoon = ($rs['status'] === 'Active' && strtotime($rs['expires_at']) < time() + 7200);
                    ?>
                        <tr>
                            <td><code><?= e($rs['reservation_code']) ?></code></td>
                            <td><a href="<?= e(url('pages/requests.php?view=' . $rs['request_id'])) ?>"><?= e($rs['request_code']) ?></a><div class="text-muted"><?= e($rs['patient_name']) ?></div></td>
                            <td><code><?= e($rs['barcode']) ?></code> <?= blood_group_badge($rs['confirmed_blood_group']) ?> <?= e($rs['short_code']) ?></td>
                            <td><?= format_datetime($rs['expires_at']) ?> <?= $expSoon ? '<div class="text-danger fw-semibold">Expiring soon!</div>' : '' ?></td>
                            <td><?= status_badge($rs['status']) ?></td>
                            <td>
                                <?php if ($rs['status'] === 'Active' && has_perm('reservations.reject')): ?>
                                <form method="post" onsubmit="return confirm('Release reservation <?= e($rs['reservation_code']) ?>?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="release_reservation">
                                    <input type="hidden" name="reservation_id" value="<?= (int)$rs['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Release</button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
