<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('donations.view');

$donationTypes = get_lookups('donation_type');
$screeningTests = get_lookups('screening_test');
$wbComponent = db_fetch_one("SELECT * FROM blood_components WHERE code = 'WB' AND is_deleted = 0 LIMIT 1");
$quarantineLoc = db_fetch_one("SELECT * FROM storage_locations WHERE storage_type LIKE '%Quarantine%' AND is_deleted = 0 ORDER BY id ASC LIMIT 1")
    ?: db_fetch_one("SELECT * FROM storage_locations WHERE is_deleted = 0 ORDER BY id ASC LIMIT 1");
$staffUsers = db_fetch_all("SELECT id, full_name FROM users WHERE is_deleted = 0 AND status = 'active' ORDER BY full_name ASC");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'register_donation') {
        require_perm('donations.create');
        $donorId = (int)($_POST['donor_id'] ?? 0);
        $screeningId = (int)($_POST['screening_id'] ?? 0);
        $donDate = trim((string)($_POST['donation_date'] ?? date('Y-m-d')));
        $donTime = trim((string)($_POST['donation_time'] ?? date('H:i:s')));
        $donType = trim((string)($_POST['donation_type'] ?? 'Whole Blood'));
        $location = trim((string)($_POST['collection_location'] ?? 'Main Donor Room'));
        $staffId = (int)($_POST['collection_staff_id'] ?? current_user()['id']);
        $notes = trim((string)($_POST['notes'] ?? ''));

        $donor = db_fetch_one("SELECT * FROM donors WHERE id = ? AND is_deleted = 0", [$donorId], 'i');
        if (!$donor) {
            set_flash('danger', 'Donor not found.');
            redirect('pages/donations.php');
        }
        if ($donor['status'] !== 'Active') {
            set_flash('danger', "Donor {$donor['donor_code']} is currently {$donor['status']} and cannot donate.");
            redirect('pages/donations.php?action=new&donor_id=' . $donorId);
        }

        // Check approved screening (Rule 3 & Section 4.2)
        $screening = $screeningId > 0
            ? db_fetch_one("SELECT * FROM donor_screenings WHERE id = ? AND donor_id = ?", [$screeningId, $donorId], 'ii')
            : db_fetch_one("SELECT * FROM donor_screenings WHERE donor_id = ? AND eligibility_status = 'Eligible' AND approved_by IS NOT NULL AND DATE(screening_date) >= DATE_SUB(CURDATE(), INTERVAL 2 DAY) ORDER BY id DESC LIMIT 1", [$donorId], 'i');

        $initialStatus = ($screening && $screening['eligibility_status'] === 'Eligible' && !empty($screening['approved_by']))
            ? 'Screening Approved'
            : 'Screening Pending';

        db_begin();
        try {
            $donCode = next_document_number('donation');
            $newId = db_insert(
                "INSERT INTO donations (donation_code, donor_id, screening_id, donation_date, donation_time, donation_type, collection_location, collection_staff_id, medical_officer_id, status, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $donCode, $donorId, ($screening ? (int)$screening['id'] : null), $donDate, $donTime,
                    $donType, $location, $staffId, ($screening['approved_by'] ?? null), $initialStatus, $notes, (int)current_user()['id']
                ]
            );
            audit_log('DONATION_REGISTERED', 'donations', $newId, $donCode, null, ['donor' => $donor['donor_code'], 'status' => $initialStatus]);
            db_commit();
            set_flash('success', "Donation {$donCode} registered ({$initialStatus}).");
            redirect('pages/donations.php?view=' . $newId);
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Error registering donation: ' . $e->getMessage());
            redirect('pages/donations.php');
        }
    } elseif ($action === 'finalize_collection') {
        require_perm('donations.create');
        $donId = (int)($_POST['donation_id'] ?? 0);
        $bagType = trim((string)($_POST['bag_type'] ?? 'Triple Bag'));
        $anticoag = trim((string)($_POST['anticoagulant_type'] ?? 'CPDA-1'));
        $volume = max(50, (int)($_POST['volume_ml'] ?? 450));
        $storageLocId = (int)($_POST['storage_location_id'] ?? ($quarantineLoc['id'] ?? 1));
        $collectionOutcome = trim((string)($_POST['collection_outcome'] ?? 'Collected'));
        $reactionSeverity = trim((string)($_POST['reaction_severity'] ?? 'No reaction'));
        $reactionSymptoms = trim((string)($_POST['reaction_symptoms'] ?? ''));
        $reactionIntervention = trim((string)($_POST['reaction_intervention'] ?? ''));
        $subToken = $_POST['sub_token'] ?? '';

        if (!consume_submission_token('collect_' . $donId, $subToken)) {
            set_flash('warning', 'Duplicate submission prevented. Please inspect the donation record.');
            redirect('pages/donations.php?view=' . $donId);
        }

        $don = db_fetch_one(
            "SELECT d.*, dnr.donor_code, dnr.blood_group, dnr.gender
             FROM donations d
             INNER JOIN donors dnr ON dnr.id = d.donor_id
             WHERE d.id = ? AND d.is_deleted = 0",
            [$donId], 'i'
        );
        if (!$don) {
            set_flash('danger', 'Donation not found.');
            redirect('pages/donations.php');
        }
        if ($don['status'] === 'Collected') {
            set_flash('warning', 'Blood collection already finalized for this donation.');
            redirect('pages/donations.php?view=' . $donId);
        }

        // Enforce Mandatory Approved Screening before collection completion!
        $scr = $don['screening_id']
            ? db_fetch_one("SELECT * FROM donor_screenings WHERE id = ?", [(int)$don['screening_id']], 'i')
            : db_fetch_one("SELECT * FROM donor_screenings WHERE donor_id = ? AND eligibility_status = 'Eligible' AND approved_by IS NOT NULL ORDER BY id DESC LIMIT 1", [(int)$don['donor_id']], 'i');

        if (!$scr || $scr['eligibility_status'] !== 'Eligible' || empty($scr['approved_by'])) {
            set_flash('danger', 'Blocked: Donor screening must be Eligible and approved by an authorized Medical Officer before finalizing blood collection.');
            redirect('pages/donations.php?view=' . $donId);
        }

        db_begin();
        try {
            if ($collectionOutcome === 'Collection Failed') {
                db_exec("UPDATE donations SET status = 'Collection Failed', reaction_recorded = 1 WHERE id = ?", [$donId], 'i');
                $rctCode = next_document_number('reaction');
                db_insert(
                    "INSERT INTO donor_reactions (reaction_code, donation_id, donor_id, reaction_time, symptoms, severity, intervention, staff_id, outcome)
                     VALUES (?, ?, ?, NOW(), ?, ?, ?, ?, 'Collection Aborted')",
                    [$rctCode, $donId, (int)$don['donor_id'], ($reactionSymptoms ?: 'Collection failure'), $reactionSeverity, $reactionIntervention, (int)current_user()['id']]
                );
                audit_log('DONATION_COLLECTION_FAILED', 'donations', $donId, $don['donation_code']);
                db_commit();
                set_flash('warning', 'Donation marked as Collection Failed and reaction logged.');
                redirect('pages/donations.php?view=' . $donId);
            }

            // Generate unique Blood Bag Barcode (e.g., BB-26-00000001)
            $bagCode = next_document_number('blood_bag');
            $shelfDays = (int)($wbComponent['default_shelf_life_days'] ?? 35);
            $expiryDate = date('Y-m-d', strtotime($don['donation_date'] . " +{$shelfDays} days"));
            $compId = (int)($wbComponent['id'] ?? 1);
            $qrPayload = json_encode(['unit' => $bagCode, 'don' => $don['donation_code'], 'bg' => $don['blood_group'], 'exp' => $expiryDate]);

            $unitId = db_insert(
                "INSERT INTO blood_units
                 (unit_code, barcode, qr_data, donation_id, donor_id, component_id, is_component, collection_datetime, collection_staff_id, bag_type, anticoagulant_type, volume_ml, initial_blood_group, group_status, testing_status, processing_status, inventory_status, storage_location_id, expiry_date, is_quarantined, quarantine_reason)
                 VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, 'Pending', 'Pending', 'Unprocessed', 'Testing Pending', ?, ?, 1, 'Awaiting Mandatory Lab Grouping & TTI Screening')",
                [
                    $bagCode, $bagCode, $qrPayload, $donId, (int)$don['donor_id'], $compId,
                    $don['donation_date'] . ' ' . $don['donation_time'],
                    (int)($don['collection_staff_id'] ?: current_user()['id']),
                    $bagType, $anticoag, $volume, $don['blood_group'], $storageLocId, $expiryDate
                ]
            );

            // Mandatory Blood Group Test row
            db_insert(
                "INSERT INTO blood_group_tests (blood_unit_id, sample_id, abo_group, rh_factor, status, tested_at)
                 VALUES (?, ?, ?, ?, 'Pending', NOW())",
                [$unitId, 'SMP-' . $bagCode, preg_replace('/[+-]/', '', $don['blood_group']), (str_ends_with($don['blood_group'], '-') ? 'Negative' : 'Positive')]
            );

            // Mandatory TTI Screening Test rows from dynamic lookups
            foreach ($screeningTests as $st) {
                $isMand = !empty($st['meta']['mandatory']) ? 1 : 0;
                $method = $st['meta']['default_method'] ?? 'ELISA';
                db_insert(
                    "INSERT INTO blood_unit_tests (blood_unit_id, test_code, test_name, sample_id, method_kit, result, is_mandatory)
                     VALUES (?, ?, ?, ?, ?, 'Pending', ?)",
                    [$unitId, $st['item_code'], $st['item_label'], 'SMP-' . $bagCode, $method, $isMand]
                );
            }

            // Record Donor Reaction (Section 25: prevent reaction record from being omitted during donation closure)
            $rctCode = next_document_number('reaction');
            db_insert(
                "INSERT INTO donor_reactions (reaction_code, donation_id, donor_id, reaction_time, symptoms, severity, intervention, staff_id, outcome)
                 VALUES (?, ?, ?, NOW(), ?, ?, ?, ?, 'Completed')",
                [$rctCode, $donId, (int)$don['donor_id'], ($reactionSymptoms ?: 'None'), $reactionSeverity, ($reactionIntervention ?: 'Standard post-donation observation'), (int)current_user()['id']]
            );

            // Mandatory Inventory Movement Ledger entry
            record_inventory_movement([
                'blood_unit_id' => $unitId,
                'from_status' => null,
                'to_status' => 'Testing Pending',
                'from_location_id' => null,
                'to_location_id' => $storageLocId,
                'transaction_type' => 'Collection',
                'quantity' => 1,
                'reference_type' => 'donation',
                'reference_id' => $donId,
                'reference_code' => $don['donation_code'],
                'reason' => 'Whole blood collection completed; quarantined pending laboratory screening',
            ]);

            // Update donation and donor interval dates
            $intervalDays = $don['gender'] === 'Female' ? (int)setting('donation_interval_female_days', 120) : (int)setting('donation_interval_male_days', 90);
            $nextEligible = date('Y-m-d', strtotime($don['donation_date'] . " +{$intervalDays} days"));

            db_exec("UPDATE donations SET status = 'Collected', screening_id = ?, reaction_recorded = 1 WHERE id = ?", [(int)$scr['id'], $donId], 'ii');
            db_exec(
                "UPDATE donors SET last_donation_date = ?, next_eligible_date = ?, total_donations = total_donations + 1 WHERE id = ?",
                [$don['donation_date'], $nextEligible, (int)$don['donor_id']],
                'ssi'
            );

            // Log automatic Thank-You notification entry (safe without SMS API)
            $donorFull = db_fetch_one("SELECT full_name, mobile, contact_permission FROM donors WHERE id = ?", [(int)$don['donor_id']], 'i');
            if ($donorFull && $donorFull['contact_permission']) {
                $msgText = "Dear {$donorFull['full_name']}, thank you for donating blood ({$don['donation_code']}) at " . setting('blood_bank_short_name', 'Blood Bank') . ". Your gift saves lives!";
                db_insert(
                    "INSERT INTO notifications (channel, recipient_name, mobile_number, message_type, message_content, delivery_status, related_type, related_id, sent_by)
                     VALUES ('SMS', ?, ?, 'Donation Thank-You', ?, ?, 'donation', ?, ?)",
                    [$donorFull['full_name'], $donorFull['mobile'], $msgText, (setting('sms_enabled', false) ? 'Queued' : 'Simulated'), $donId, (int)current_user()['id']]
                );
            }

            audit_log('BLOOD_COLLECTED', 'donations', $donId, $don['donation_code'], null, ['unit_barcode' => $bagCode, 'volume_ml' => $volume]);
            db_commit();
            set_flash('success', "Collection finalized! Blood Bag Barcode {$bagCode} assigned and routed to Laboratory Testing.");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Collection error: ' . $e->getMessage());
        }
        redirect('pages/donations.php?view=' . $donId);
    } elseif ($action === 'cancel_donation') {
        require_perm('donations.reject');
        $donId = (int)($_POST['donation_id'] ?? 0);
        $d = db_fetch_one("SELECT donation_code, status FROM donations WHERE id = ? AND is_deleted = 0", [$donId], 'i');
        if ($d && $d['status'] !== 'Collected') {
            db_exec("UPDATE donations SET status = 'Cancelled' WHERE id = ?", [$donId], 'i');
            audit_log('DONATION_CANCELLED', 'donations', $donId, $d['donation_code'], ['status' => $d['status']], ['status' => 'Cancelled']);
            set_flash('info', "Donation {$d['donation_code']} cancelled.");
        }
        redirect('pages/donations.php');
    }
}

// Printable Bag Barcode Label View
if (isset($_GET['print_label'])) {
    $uid = (int)$_GET['print_label'];
    $unit = db_fetch_one(
        "SELECT bu.*, bc.name AS comp_name, dnr.donor_code, dnr.full_name AS donor_name, don.donation_code
         FROM blood_units bu
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         INNER JOIN donors dnr ON dnr.id = bu.donor_id
         INNER JOIN donations don ON don.id = bu.donation_id
         WHERE bu.id = ? AND bu.is_deleted = 0",
        [$uid], 'i'
    );
    if (!$unit) {
        set_flash('danger', 'Blood unit not found.');
        redirect('pages/donations.php');
    }
    $page_title = 'Blood Bag Label: ' . $unit['barcode'];
    $breadcrumbs = [['label' => 'Donations', 'url' => url('pages/donations.php')], ['label' => 'Print Label']];
    $page_actions = '<button onclick="window.print()" class="btn btn-sm btn-blood"><i class="bi bi-printer me-1"></i>Print Label</button>';
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="bbms-card p-4 mx-auto" style="max-width: 460px;">
        <div class="d-flex justify-content-between align-items-start border-bottom pb-2 mb-2">
            <div>
                <div class="fw-bold"><?= e(setting('blood_bank_short_name')) ?></div>
                <div class="small text-muted"><?= e($unit['comp_name']) ?> &bull; <?= (int)$unit['volume_ml'] ?> mL</div>
            </div>
            <div class="fs-3 fw-bold text-danger"><?= e($unit['confirmed_blood_group'] ?: $unit['initial_blood_group']) ?></div>
        </div>
        <div class="row align-items-center g-2 my-2">
            <div class="col-8">
                <div data-barcode="<?= e($unit['barcode']) ?>" data-barcode-height="48"></div>
            </div>
            <div class="col-4 text-end">
                <div data-qrcode="<?= e($unit['barcode']) ?>" data-qr-cell="2"></div>
            </div>
        </div>
        <div class="small border-top pt-2 mt-2 d-flex justify-content-between">
            <span>Collected: <strong><?= format_date($unit['collection_datetime']) ?></strong></span>
            <span>Expires: <strong class="text-danger"><?= format_date($unit['expiry_date']) ?></strong></span>
        </div>
        <div class="small text-muted mt-1">
            Donation: <?= e($unit['donation_code']) ?> &bull; Status: <?= e($unit['inventory_status']) ?>
        </div>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

// Single Donation Detail & Collection Page
$viewId = (int)($_GET['view'] ?? 0);
if ($viewId > 0) {
    $don = db_fetch_one(
        "SELECT d.*, dnr.donor_code, dnr.full_name, dnr.blood_group, dnr.gender, dnr.mobile,
                ds.eligibility_status, ds.hemoglobin_gdl, ds.weight_kg, ds.bp_systolic, ds.bp_diastolic, ds.approved_by AS scr_approved_by
         FROM donations d
         INNER JOIN donors dnr ON dnr.id = d.donor_id
         LEFT JOIN donor_screenings ds ON ds.id = d.screening_id
         WHERE d.id = ? AND d.is_deleted = 0",
        [$viewId], 'i'
    );
    if (!$don) {
        set_flash('danger', 'Donation not found.');
        redirect('pages/donations.php');
    }
    $bag = db_fetch_one(
        "SELECT bu.*, sl.location_name, bc.name AS component_name
         FROM blood_units bu
         INNER JOIN blood_components bc ON bc.id = bu.component_id
         LEFT JOIN storage_locations sl ON sl.id = bu.storage_location_id
         WHERE bu.donation_id = ? AND bu.is_component = 0 AND bu.is_deleted = 0 LIMIT 1",
        [$viewId], 'i'
    );
    $storageLocations = db_fetch_all("SELECT * FROM storage_locations WHERE is_deleted = 0 AND is_active = 1 ORDER BY id ASC");
    $canCollect = ($don['eligibility_status'] === 'Eligible' && !empty($don['scr_approved_by']));

    $page_title = 'Donation: ' . $don['donation_code'];
    $breadcrumbs = [['label' => 'Donations', 'url' => url('pages/donations.php')], ['label' => $don['donation_code']]];
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="row g-3">
        <div class="col-lg-5">
            <div class="bbms-card p-3">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h6 fw-bold mb-0">Donation Overview</h2>
                    <?= status_badge($don['status']) ?>
                </div>
                <dl class="row small mb-0">
                    <dt class="col-5 text-muted">Donation ID</dt><dd class="col-7 fw-bold"><?= e($don['donation_code']) ?></dd>
                    <dt class="col-5 text-muted">Donor</dt><dd class="col-7"><a href="<?= e(url('pages/donors.php?view=' . $don['donor_id'])) ?>"><?= e($don['donor_code']) ?> — <?= e($don['full_name']) ?></a></dd>
                    <dt class="col-5 text-muted">Initial Blood Group</dt><dd class="col-7"><?= blood_group_badge($don['blood_group']) ?></dd>
                    <dt class="col-5 text-muted">Date / Time</dt><dd class="col-7"><?= format_date($don['donation_date']) ?> <?= e($don['donation_time']) ?></dd>
                    <dt class="col-5 text-muted">Type / Location</dt><dd class="col-7"><?= e($don['donation_type']) ?> &bull; <?= e($don['collection_location']) ?></dd>
                    <dt class="col-5 text-muted">Screening Status</dt><dd class="col-7"><?= $don['eligibility_status'] ? status_badge($don['eligibility_status']) : '<span class="text-danger">No Screening Linked</span>' ?></dd>
                </dl>
                <?php if (!$canCollect && $don['status'] !== 'Collected'): ?>
                <div class="alert alert-warning small mt-3 mb-0">
                    <i class="bi bi-shield-exclamation me-1"></i>Medical Officer screening approval is required before blood bag collection can be finalized.
                    <div class="mt-2"><a href="<?= e(url('pages/donor_screening.php?donor_id=' . $don['donor_id'])) ?>" class="btn btn-sm btn-outline-dark">Go to Donor Screening</a></div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-lg-7">
            <?php if ($bag): ?>
            <div class="bbms-card p-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h6 fw-bold mb-0">Collected Blood Bag &amp; Barcode</h2>
                    <a href="<?= e(url('pages/donations.php?print_label=' . $bag['id'])) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer me-1"></i>Print Bag Label</a>
                </div>
                <div class="row align-items-center g-3 mb-3 p-3 bg-light rounded border">
                    <div class="col-sm-8">
                        <div class="small text-muted">Unique Blood Bag Barcode</div>
                        <div class="fs-5 fw-bold mb-1"><code><?= e($bag['barcode']) ?></code></div>
                        <div data-barcode="<?= e($bag['barcode']) ?>" data-barcode-height="42"></div>
                    </div>
                    <div class="col-sm-4 text-sm-end">
                        <div data-qrcode="<?= e($bag['barcode']) ?>" data-qr-cell="3"></div>
                    </div>
                </div>
                <dl class="row small mb-0">
                    <dt class="col-4 text-muted">Bag / Anticoagulant</dt><dd class="col-8"><?= e($bag['bag_type']) ?> &bull; <?= e($bag['anticoagulant_type']) ?> &bull; <?= (int)$bag['volume_ml'] ?> mL</dd>
                    <dt class="col-4 text-muted">Storage Location</dt><dd class="col-8"><?= e($bag['location_name'] ?: 'Unassigned') ?></dd>
                    <dt class="col-4 text-muted">Expiry Date</dt><dd class="col-8 fw-semibold"><?= format_date($bag['expiry_date']) ?></dd>
                    <dt class="col-4 text-muted">Lab &amp; Inventory Status</dt><dd class="col-8"><?= status_badge($bag['testing_status']) ?> <?= status_badge($bag['inventory_status']) ?></dd>
                </dl>
                <div class="mt-3 d-flex gap-2">
                    <?php if (has_perm('laboratory.view')): ?>
                    <a href="<?= e(url('pages/laboratory.php?unit_id=' . $bag['id'])) ?>" class="btn btn-sm btn-blood">Open in Laboratory</a>
                    <?php endif; ?>
                    <a href="<?= e(url('pages/inventory.php?view=' . $bag['id'])) ?>" class="btn btn-sm btn-outline-primary">Unit Traceability</a>
                </div>
            </div>
            <?php elseif ($canCollect && $don['status'] !== 'Cancelled' && $don['status'] !== 'Collection Failed' && has_perm('donations.create')): ?>
            <div class="bbms-card p-4">
                <h2 class="h6 fw-bold mb-3">Finalize Blood Bag Collection</h2>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="finalize_collection">
                    <input type="hidden" name="donation_id" value="<?= (int)$don['id'] ?>">
                    <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('collect_' . $don['id'])) ?>">

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Bag Type</label>
                            <select name="bag_type" class="form-select form-select-sm">
                                <option value="Triple Bag">Triple Bag (450 mL)</option>
                                <option value="Quadruple Bag">Quadruple Bag (450 mL)</option>
                                <option value="Double Bag">Double Bag (450 mL)</option>
                                <option value="Single Bag">Single Bag (350/450 mL)</option>
                                <option value="Apheresis Kit">Apheresis Kit</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Anticoagulant</label>
                            <select name="anticoagulant_type" class="form-select form-select-sm">
                                <option value="CPDA-1">CPDA-1</option>
                                <option value="CPD-SAGM">CPD-SAGM</option>
                                <option value="ACD-A">ACD-A</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Volume (mL) *</label>
                            <input type="number" name="volume_ml" class="form-control form-control-sm" value="450" min="50" max="700" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Quarantine / Initial Storage Location *</label>
                            <select name="storage_location_id" class="form-select form-select-sm" required>
                                <?php foreach ($storageLocations as $sl): ?>
                                <option value="<?= (int)$sl['id'] ?>" <?= ($quarantineLoc && (int)$sl['id'] === (int)$quarantineLoc['id']) ? 'selected' : '' ?>>
                                    <?= e($sl['location_code']) ?> — <?= e($sl['location_name']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Collection Outcome *</label>
                            <select name="collection_outcome" class="form-select form-select-sm">
                                <option value="Collected">Collected Successfully (Generate Bag Barcode)</option>
                                <option value="Collection Failed">Collection Failed / Aborted</option>
                            </select>
                        </div>
                    </div>

                    <div class="border rounded p-3 bg-light mb-3">
                        <div class="fw-semibold small mb-2">Mandatory Donor Reaction Assessment (Required on Closure)</div>
                        <div class="row g-2">
                            <div class="col-md-4">
                                <label class="form-label small">Reaction Severity</label>
                                <select name="reaction_severity" class="form-select form-select-sm" required>
                                    <option value="No reaction">No reaction</option>
                                    <option value="Mild reaction">Mild reaction</option>
                                    <option value="Moderate reaction">Moderate reaction</option>
                                    <option value="Severe reaction">Severe reaction</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small">Symptoms (if any)</label>
                                <input type="text" name="reaction_symptoms" class="form-control form-control-sm" placeholder="None / Dizziness / Hematoma...">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small">Intervention</label>
                                <input type="text" name="reaction_intervention" class="form-control form-control-sm" placeholder="Observation / Fluids / Rest...">
                            </div>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-blood"><i class="bi bi-upc me-1"></i>Complete Collection &amp; Generate Barcode</button>
                </form>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

// New Donation Form
if (($_GET['action'] ?? '') === 'new') {
    require_perm('donations.create');
    $preDonorId = (int)($_GET['donor_id'] ?? 0);
    $preScreenId = (int)($_GET['screening_id'] ?? 0);
    $donorsList = db_fetch_all("SELECT id, donor_code, full_name, blood_group, status FROM donors WHERE is_deleted = 0 AND status = 'Active' ORDER BY id DESC LIMIT 200");

    $page_title = 'Register New Donation';
    $breadcrumbs = [['label' => 'Donations', 'url' => url('pages/donations.php')], ['label' => 'New']];
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="bbms-card p-4" style="max-width: 760px;">
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="register_donation">
            <input type="hidden" name="screening_id" value="<?= $preScreenId ?>">
            <div class="row g-3">
                <div class="col-12">
                    <label class="form-label small fw-semibold">Select Active Donor *</label>
                    <input type="text" class="form-control form-control-sm mb-1" placeholder="Filter donor..." data-filter-select="newDonDonor">
                    <select name="donor_id" id="newDonDonor" class="form-select" required>
                        <option value="">-- Choose Donor --</option>
                        <?php foreach ($donorsList as $dl): ?>
                        <option value="<?= (int)$dl['id'] ?>" <?= (int)$dl['id'] === $preDonorId ? 'selected' : '' ?>>
                            <?= e($dl['donor_code']) ?> — <?= e($dl['full_name']) ?> (<?= e($dl['blood_group']) ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">Donation Date *</label>
                    <input type="date" name="donation_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">Donation Time *</label>
                    <input type="time" name="donation_time" class="form-control" value="<?= date('H:i') ?>" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">Donation Type *</label>
                    <select name="donation_type" class="form-select" required>
                        <?php foreach ($donationTypes as $dt): ?>
                        <option value="<?= e($dt['item_label']) ?>"><?= e($dt['item_label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-semibold">Collection Location *</label>
                    <input type="text" name="collection_location" class="form-control" value="Main Donor Collection Hall" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-semibold">Phlebotomist / Collection Staff *</label>
                    <select name="collection_staff_id" class="form-select" required>
                        <?php foreach ($staffUsers as $su): ?>
                        <option value="<?= (int)$su['id'] ?>" <?= (int)$su['id'] === (int)current_user()['id'] ? 'selected' : '' ?>><?= e($su['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12">
                    <label class="form-label small fw-semibold">Notes</label>
                    <textarea name="notes" class="form-control" rows="2"></textarea>
                </div>
            </div>
            <div class="mt-4 d-flex gap-2">
                <button type="submit" class="btn btn-blood">Register Donation</button>
                <a href="<?= e(url('pages/donations.php')) ?>" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

// Donations List
$statusFilter = trim((string)($_GET['status'] ?? ''));
$where = ["d.is_deleted = 0"];
$params = [];
if ($statusFilter !== '') {
    $where[] = "d.status = ?";
    $params[] = $statusFilter;
}
$whereSql = implode(' AND ', $where);
$total = (int)db_fetch_val("SELECT COUNT(*) FROM donations d WHERE {$whereSql}", $params);
$pg = paginate_params($total, 20);
$donations = db_fetch_all(
    "SELECT d.*, dnr.donor_code, dnr.full_name, dnr.blood_group, bu.barcode, bu.id AS unit_id
     FROM donations d
     INNER JOIN donors dnr ON dnr.id = d.donor_id
     LEFT JOIN blood_units bu ON bu.donation_id = d.id AND bu.is_component = 0 AND bu.is_deleted = 0
     WHERE {$whereSql}
     ORDER BY d.id DESC LIMIT {$pg['per_page']} OFFSET {$pg['offset']}",
    $params
);

$page_title = 'Blood Donations & Collection';
$page_subtitle = 'Donation registration, screening gate verification, and bag barcode assignment';
$breadcrumbs = [['label' => 'Donor Operations'], ['label' => 'Donations']];
$page_actions = has_perm('donations.create') ? '<a href="' . e(url('pages/donations.php?action=new')) . '" class="btn btn-sm btn-blood"><i class="bi bi-plus-circle me-1"></i>New Donation</a>' : '';
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="bbms-card p-3 mb-3">
    <form method="get" class="row g-2 align-items-end">
        <div class="col-md-4">
            <label class="form-label small fw-semibold">Filter by Status</label>
            <select name="status" class="form-select form-select-sm">
                <option value="">All Statuses</option>
                <?php foreach (['Registered','Screening Pending','Screening Approved','Collection In Progress','Collected','Collection Failed','Cancelled'] as $st): ?>
                <option value="<?= $st ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= $st ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <button type="submit" class="btn btn-sm btn-blood">Filter</button>
        </div>
    </form>
</div>

<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
            <thead>
                <tr>
                    <th>Donation #</th>
                    <th>Donor</th>
                    <th>Date &amp; Type</th>
                    <th>Bag Barcode</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($donations)): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">No donation records yet.</td></tr>
            <?php else: foreach ($donations as $dn): ?>
                <tr>
                    <td><a href="<?= e(url('pages/donations.php?view=' . $dn['id'])) ?>" class="fw-bold text-decoration-none"><?= e($dn['donation_code']) ?></a></td>
                    <td>
                        <div class="fw-semibold"><?= e($dn['full_name']) ?></div>
                        <div class="text-muted"><?= e($dn['donor_code']) ?> &bull; <?= blood_group_badge($dn['blood_group']) ?></div>
                    </td>
                    <td><?= format_date($dn['donation_date']) ?> <?= e(substr($dn['donation_time'], 0, 5)) ?><br><span class="text-muted"><?= e($dn['donation_type']) ?></span></td>
                    <td><?= $dn['barcode'] ? '<a href="' . e(url('pages/inventory.php?view=' . $dn['unit_id'])) . '"><code>' . e($dn['barcode']) . '</code></a>' : '<span class="text-muted">Not collected</span>' ?></td>
                    <td><?= status_badge($dn['status']) ?></td>
                    <td>
                        <div class="d-flex gap-1">
                            <a href="<?= e(url('pages/donations.php?view=' . $dn['id'])) ?>" class="btn btn-sm btn-outline-primary">Open</a>
                            <?php if ($dn['unit_id']): ?>
                            <a href="<?= e(url('pages/donations.php?print_label=' . $dn['unit_id'])) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer"></i></a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <div class="p-3 pt-0"><?= render_pagination($pg, 'pages/donations.php') ?></div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
