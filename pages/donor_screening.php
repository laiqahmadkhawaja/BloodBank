<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('donor_screening.view');

$deferralReasons = get_lookups('deferral_reason');
$minAge = (int)setting('donor_min_age', 18);
$maxAge = (int)setting('donor_max_age', 65);
$minWeight = (float)setting('donor_min_weight_kg', 50);
$minHbMale = (float)setting('donor_min_hb_male', 13.0);
$minHbFemale = (float)setting('donor_min_hb_female', 12.5);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_screening') {
        require_perm('donor_screening.create');
        $donorId = (int)($_POST['donor_id'] ?? 0);
        $donor = db_fetch_one("SELECT * FROM donors WHERE id = ? AND is_deleted = 0", [$donorId], 'i');
        if (!$donor) {
            set_flash('danger', 'Selected donor not found.');
            redirect('pages/donor_screening.php');
        }
        if ($donor['status'] === 'Permanently Deferred') {
            set_flash('danger', 'This donor is Permanently Deferred and cannot be cleared for donation.');
            redirect('pages/donor_screening.php?donor_id=' . $donorId);
        }

        $bpSys = (int)($_POST['bp_systolic'] ?? 0);
        $bpDia = (int)($_POST['bp_diastolic'] ?? 0);
        $tempC = (float)($_POST['temperature_c'] ?? 0);
        $pulse = (int)($_POST['pulse_bpm'] ?? 0);
        $weight = (float)($_POST['weight_kg'] ?? 0);
        $hb = (float)($_POST['hemoglobin_gdl'] ?? 0);
        $medHistory = trim((string)($_POST['medical_history_notes'] ?? ''));
        $medRisk = trim((string)($_POST['medication_risk_notes'] ?? ''));
        $remarks = trim((string)($_POST['medical_officer_remarks'] ?? ''));
        $decision = trim((string)($_POST['eligibility_status'] ?? 'Pending Screening'));
        $reasonCode = trim((string)($_POST['deferral_reason_code'] ?? ''));
        $returnDate = trim((string)($_POST['deferral_until'] ?? ''));
        $questionnaire = [
            'feeling_well' => isset($_POST['q_feeling_well']),
            'no_recent_fever' => isset($_POST['q_no_fever']),
            'no_recent_antibiotics' => isset($_POST['q_no_antibiotics']),
            'no_high_risk_exposure' => isset($_POST['q_no_risk']),
            'adequate_sleep_meal' => isset($_POST['q_meal_sleep']),
        ];

        $allowedDecisions = ['Pending Screening', 'Eligible', 'Temporarily Deferred', 'Permanently Deferred', 'Rejected for Current Donation'];
        if (!in_array($decision, $allowedDecisions, true)) {
            $decision = 'Pending Screening';
        }
        // Only authorized medical approvers can finalize Eligible or Deferred immediately
        $canApprove = has_perm('donor_screening.approve');
        $approvedBy = null;
        $approvedAt = null;
        $finalDecision = $decision;
        if ($decision !== 'Pending Screening') {
            if ($canApprove) {
                $approvedBy = (int)current_user()['id'];
                $approvedAt = date('Y-m-d H:i:s');
            } else {
                // Record recommendation in remarks and keep Pending Screening until Medical Officer approves
                $remarks = trim("[Proposed: {$decision}] " . $remarks);
                $finalDecision = 'Pending Screening';
            }
        }

        $reasonLabel = null;
        foreach ($deferralReasons as $dr) {
            if ($dr['item_code'] === $reasonCode) {
                $reasonLabel = $dr['item_label'];
                break;
            }
        }

        db_begin();
        try {
            $scId = db_insert(
                "INSERT INTO donor_screenings
                 (donor_id, screening_date, bp_systolic, bp_diastolic, temperature_c, pulse_bpm, weight_kg, hemoglobin_gdl, questionnaire_json, medical_history_notes, medication_risk_notes, eligibility_status, deferral_reason_code, deferral_reason_text, deferral_until, medical_officer_id, medical_officer_remarks, approved_by, approved_at, created_by)
                 VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $donorId, $bpSys, $bpDia, $tempC, $pulse, $weight, $hb, json_encode($questionnaire),
                    $medHistory, $medRisk, $finalDecision, ($reasonCode ?: null), $reasonLabel, ($returnDate ?: null),
                    $approvedBy, $remarks, $approvedBy, $approvedAt, (int)current_user()['id']
                ]
            );

            if ($approvedBy !== null && in_array($finalDecision, ['Temporarily Deferred', 'Permanently Deferred', 'Rejected for Current Donation'], true)) {
                $defType = match ($finalDecision) {
                    'Permanently Deferred' => 'Permanent',
                    'Temporarily Deferred' => 'Temporary',
                    default => 'Current Rejection',
                };
                db_insert(
                    "INSERT INTO donor_deferrals (donor_id, screening_id, deferral_type, reason_code, reason_text, deferral_date, expected_return_date, medical_officer_id, remarks, status)
                     VALUES (?, ?, ?, ?, ?, CURDATE(), ?, ?, ?, 'Active')",
                    [$donorId, $scId, $defType, ($reasonCode ?: null), ($reasonLabel ?: 'Medical Officer Deferral'), ($returnDate ?: null), $approvedBy, $remarks]
                );
                if ($finalDecision === 'Permanently Deferred') {
                    db_exec("UPDATE donors SET status = 'Permanently Deferred' WHERE id = ?", [$donorId], 'i');
                } elseif ($finalDecision === 'Temporarily Deferred') {
                    db_exec("UPDATE donors SET status = 'Deferred', next_eligible_date = ? WHERE id = ?", [($returnDate ?: null), $donorId], 'si');
                }
            }

            audit_log('DONOR_SCREENING_RECORDED', 'donor_screening', $scId, $donor['donor_code'], null, ['status' => $finalDecision, 'hb' => $hb, 'wt' => $weight]);
            db_commit();
            set_flash('success', $approvedBy ? "Donor screening saved & approved ({$finalDecision})." : "Screening saved as Pending Screening (requires Medical Officer approval).");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Error saving donor screening: ' . $e->getMessage());
        }
        redirect('pages/donor_screening.php?donor_id=' . $donorId);
    } elseif ($action === 'approve_screening') {
        require_perm('donor_screening.approve');
        $scId = (int)($_POST['screening_id'] ?? 0);
        $decision = trim((string)($_POST['eligibility_status'] ?? 'Eligible'));
        $reasonCode = trim((string)($_POST['deferral_reason_code'] ?? ''));
        $returnDate = trim((string)($_POST['deferral_until'] ?? ''));
        $remarks = trim((string)($_POST['medical_officer_remarks'] ?? ''));

        $sc = db_fetch_one("SELECT ds.*, d.donor_code FROM donor_screenings ds INNER JOIN donors d ON d.id = ds.donor_id WHERE ds.id = ?", [$scId], 'i');
        if (!$sc) {
            set_flash('danger', 'Screening record not found.');
            redirect('pages/donor_screening.php');
        }
        $reasonLabel = null;
        foreach ($deferralReasons as $dr) {
            if ($dr['item_code'] === $reasonCode) {
                $reasonLabel = $dr['item_label'];
                break;
            }
        }

        db_begin();
        try {
            $uid = (int)current_user()['id'];
            db_exec(
                "UPDATE donor_screenings SET eligibility_status=?, deferral_reason_code=?, deferral_reason_text=?, deferral_until=?, medical_officer_id=?, medical_officer_remarks=?, approved_by=?, approved_at=NOW() WHERE id=?",
                [$decision, ($reasonCode ?: null), $reasonLabel, ($returnDate ?: null), $uid, $remarks, $uid, $scId],
                'ssssisii'
            );
            if (in_array($decision, ['Temporarily Deferred', 'Permanently Deferred', 'Rejected for Current Donation'], true)) {
                $defType = $decision === 'Permanently Deferred' ? 'Permanent' : ($decision === 'Temporarily Deferred' ? 'Temporary' : 'Current Rejection');
                db_insert(
                    "INSERT INTO donor_deferrals (donor_id, screening_id, deferral_type, reason_code, reason_text, deferral_date, expected_return_date, medical_officer_id, remarks, status)
                     VALUES (?, ?, ?, ?, ?, CURDATE(), ?, ?, ?, 'Active')",
                    [(int)$sc['donor_id'], $scId, $defType, ($reasonCode ?: null), ($reasonLabel ?: 'Medical Officer Decision'), ($returnDate ?: null), $uid, $remarks]
                );
                if ($decision === 'Permanently Deferred') {
                    db_exec("UPDATE donors SET status = 'Permanently Deferred' WHERE id = ?", [(int)$sc['donor_id']], 'i');
                } elseif ($decision === 'Temporarily Deferred') {
                    db_exec("UPDATE donors SET status = 'Deferred', next_eligible_date = ? WHERE id = ?", [($returnDate ?: null), (int)$sc['donor_id']], 'si');
                }
            } else {
                // Eligible: ensure donor isn't stuck on temporary deferred if return date passed
                db_exec("UPDATE donors SET status = 'Active' WHERE id = ? AND status = 'Deferred'", [(int)$sc['donor_id']], 'i');
            }
            audit_log('DONOR_SCREENING_APPROVED', 'donor_screening', $scId, $sc['donor_code'], ['status' => $sc['eligibility_status']], ['status' => $decision], $remarks);
            db_commit();
            set_flash('success', "Screening #{$scId} finalized as {$decision}.");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Failed to approve screening.');
        }
        redirect('pages/donor_screening.php?donor_id=' . (int)$sc['donor_id']);
    }
}

$selectedDonorId = (int)($_GET['donor_id'] ?? 0);
$selectedDonor = $selectedDonorId > 0 ? db_fetch_one("SELECT * FROM donors WHERE id = ? AND is_deleted = 0", [$selectedDonorId], 'i') : null;
$donorsList = db_fetch_all("SELECT id, donor_code, full_name, blood_group, mobile, status FROM donors WHERE is_deleted = 0 ORDER BY id DESC LIMIT 200");

$recentScreenings = db_fetch_all(
    "SELECT ds.*, d.donor_code, d.full_name, d.blood_group, d.gender, d.dob, ap.full_name AS approver_name
     FROM donor_screenings ds
     INNER JOIN donors d ON d.id = ds.donor_id
     LEFT JOIN users ap ON ap.id = ds.approved_by
     " . ($selectedDonorId > 0 ? "WHERE ds.donor_id = " . $selectedDonorId : "") . "
     ORDER BY ds.id DESC LIMIT 30"
);

$page_title = 'Donor Eligibility & Medical Screening';
$page_subtitle = 'Pre-donation vitals, hemoglobin check, deferral tracking, and Medical Officer approval';
$breadcrumbs = [['label' => 'Donor Operations'], ['label' => 'Donor Screening']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="alert alert-light border small mb-3">
    <i class="bi bi-info-circle text-primary me-1"></i>
    <strong>Policy Reference Thresholds:</strong> Age <?= $minAge ?>–<?= $maxAge ?> yrs &bull; Min Weight <?= $minWeight ?> kg &bull; Min Hb: Male <?= $minHbMale ?> g/dL, Female <?= $minHbFemale ?> g/dL.
    <em>Software displays reference thresholds only; clinical eligibility decisions require authorized Medical Officer approval.</em>
</div>

<div class="row g-3">
    <?php if (has_perm('donor_screening.create')): ?>
    <div class="col-lg-5">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">New Pre-Donation Screening</h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_screening">

                <div class="mb-2">
                    <label class="form-label small fw-semibold">Select Donor *</label>
                    <input type="text" class="form-control form-control-sm mb-1" placeholder="Filter donor list..." data-filter-select="screeningDonorSelect">
                    <select name="donor_id" id="screeningDonorSelect" class="form-select form-select-sm" required>
                        <option value="">-- Choose Donor --</option>
                        <?php foreach ($donorsList as $dl): ?>
                        <option value="<?= (int)$dl['id'] ?>" <?= (int)$dl['id'] === $selectedDonorId ? 'selected' : '' ?>>
                            <?= e($dl['donor_code']) ?> — <?= e($dl['full_name']) ?> (<?= e($dl['blood_group']) ?>) [<?= e($dl['status']) ?>]
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php if ($selectedDonor):
                    $dAge = calculate_age($selectedDonor['dob']);
                    $intervalDays = $selectedDonor['gender'] === 'Female' ? (int)setting('donation_interval_female_days', 120) : (int)setting('donation_interval_male_days', 90);
                ?>
                <div class="p-2 rounded bg-light border small mb-2">
                    <strong><?= e($selectedDonor['full_name']) ?></strong> (<?= e($selectedDonor['gender']) ?>, <?= (int)$dAge ?> yrs) &bull;
                    Status: <?= status_badge($selectedDonor['status']) ?><br>
                    Last Donation: <?= format_date($selectedDonor['last_donation_date']) ?> &bull;
                    Next Eligible: <strong><?= format_date($selectedDonor['next_eligible_date']) ?></strong> (Policy interval: <?= $intervalDays ?>d)
                </div>
                <?php endif; ?>

                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">BP Systolic (mmHg) *</label>
                        <input type="number" name="bp_systolic" class="form-control form-control-sm" required value="120" min="60" max="240">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">BP Diastolic (mmHg) *</label>
                        <input type="number" name="bp_diastolic" class="form-control form-control-sm" required value="80" min="40" max="150">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Temperature (C) *</label>
                        <input type="number" step="0.1" name="temperature_c" class="form-control form-control-sm" required value="36.8" min="34" max="42">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Pulse (bpm) *</label>
                        <input type="number" name="pulse_bpm" class="form-control form-control-sm" required value="74" min="40" max="160">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Weight (kg) *</label>
                        <input type="number" step="0.1" name="weight_kg" class="form-control form-control-sm" required placeholder=">= <?= $minWeight ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Hemoglobin (g/dL) *</label>
                        <input type="number" step="0.1" name="hemoglobin_gdl" class="form-control form-control-sm" required placeholder=">= <?= $minHbMale ?>">
                    </div>
                </div>

                <div class="border rounded p-2 mb-2 bg-light-subtle small">
                    <div class="fw-semibold mb-1">Donor Health Questionnaire</div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="q_feeling_well" id="q1" checked><label class="form-check-label" for="q1">Donor feels healthy and well today</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="q_no_fever" id="q2" checked><label class="form-check-label" for="q2">No fever, flu, or acute infection in past 14 days</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="q_no_antibiotics" id="q3" checked><label class="form-check-label" for="q3">No disqualifying antibiotics/medications</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="q_no_risk" id="q4" checked><label class="form-check-label" for="q4">No surgery, tattoo, or high-risk exposure within deferral window</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="q_meal_sleep" id="q5" checked><label class="form-check-label" for="q5">Adequate meal &amp; sleep prior to donation</label></div>
                </div>

                <div class="mb-2">
                    <label class="form-label small fw-semibold">Medical History / Medication Review</label>
                    <textarea name="medical_history_notes" class="form-control form-control-sm" rows="2" placeholder="Relevant clinical history or medications..."></textarea>
                </div>

                <div class="mb-2">
                    <label class="form-label small fw-semibold">Eligibility Decision</label>
                    <select name="eligibility_status" id="eligStatusSelect" class="form-select form-select-sm">
                        <option value="Pending Screening">Pending Screening (Submit for Medical Officer)</option>
                        <?php if (has_perm('donor_screening.approve')): ?>
                        <option value="Eligible">Eligible (Approve for Collection)</option>
                        <option value="Temporarily Deferred">Temporarily Deferred</option>
                        <option value="Permanently Deferred">Permanently Deferred</option>
                        <option value="Rejected for Current Donation">Rejected for Current Donation</option>
                        <?php endif; ?>
                    </select>
                </div>

                <div class="row g-2 mb-2">
                    <div class="col-7">
                        <label class="form-label small fw-semibold">Deferral Reason (if deferred)</label>
                        <select name="deferral_reason_code" class="form-select form-select-sm">
                            <option value="">-- None --</option>
                            <?php foreach ($deferralReasons as $dr): ?>
                            <option value="<?= e($dr['item_code']) ?>"><?= e($dr['item_label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-5">
                        <label class="form-label small fw-semibold">Return Date</label>
                        <input type="date" name="deferral_until" class="form-control form-control-sm" min="<?= date('Y-m-d') ?>">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold">Medical Officer Remarks</label>
                    <textarea name="medical_officer_remarks" class="form-control form-control-sm" rows="2"></textarea>
                </div>

                <button type="submit" class="btn btn-blood w-100">Save Screening Record</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="col-lg-<?= has_perm('donor_screening.create') ? '7' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header">
                <span>Recent Screening &amp; Approval Queue</span>
                <?php if ($selectedDonorId > 0): ?>
                <a href="<?= e(url('pages/donor_screening.php')) ?>" class="btn btn-sm btn-outline-secondary">Show All Donors</a>
                <?php endif; ?>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead>
                        <tr>
                            <th>Donor</th>
                            <th>Vitals</th>
                            <th>Status</th>
                            <th>Approval / Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($recentScreenings)): ?>
                        <tr><td colspan="4" class="text-center text-muted py-4">No screening records found.</td></tr>
                    <?php else: foreach ($recentScreenings as $sc): ?>
                        <tr>
                            <td>
                                <a href="<?= e(url('pages/donors.php?view=' . $sc['donor_id'])) ?>" class="fw-bold text-decoration-none"><?= e($sc['donor_code']) ?></a>
                                <?= blood_group_badge($sc['blood_group']) ?>
                                <div class="fw-semibold"><?= e($sc['full_name']) ?></div>
                                <div class="text-muted"><?= format_datetime($sc['screening_date']) ?></div>
                            </td>
                            <td>
                                BP: <?= e($sc['bp_systolic'] . '/' . $sc['bp_diastolic']) ?> &bull; Temp: <?= e($sc['temperature_c']) ?>C<br>
                                Wt: <strong><?= e($sc['weight_kg']) ?> kg</strong> &bull; Hb: <strong><?= e($sc['hemoglobin_gdl']) ?> g/dL</strong>
                            </td>
                            <td>
                                <?= status_badge($sc['eligibility_status']) ?>
                                <?php if ($sc['deferral_reason_text']): ?><div class="text-muted mt-1"><?= e($sc['deferral_reason_text']) ?></div><?php endif; ?>
                                <?php if ($sc['medical_officer_remarks']): ?><div class="text-muted fst-italic"><?= e($sc['medical_officer_remarks']) ?></div><?php endif; ?>
                            </td>
                            <td>
                                <?php if ($sc['eligibility_status'] === 'Pending Screening' && has_perm('donor_screening.approve')): ?>
                                <form method="post" class="border rounded p-2 bg-light">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="approve_screening">
                                    <input type="hidden" name="screening_id" value="<?= (int)$sc['id'] ?>">
                                    <select name="eligibility_status" class="form-select form-select-sm mb-1" required>
                                        <option value="Eligible">Approve: Eligible</option>
                                        <option value="Temporarily Deferred">Temporarily Deferred</option>
                                        <option value="Permanently Deferred">Permanently Deferred</option>
                                        <option value="Rejected for Current Donation">Rejected for Current Donation</option>
                                    </select>
                                    <select name="deferral_reason_code" class="form-select form-select-sm mb-1">
                                        <option value="">Reason (if deferred)</option>
                                        <?php foreach ($deferralReasons as $dr): ?>
                                        <option value="<?= e($dr['item_code']) ?>"><?= e($dr['item_label']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="date" name="deferral_until" class="form-control form-control-sm mb-1" placeholder="Return date">
                                    <input type="text" name="medical_officer_remarks" class="form-control form-control-sm mb-1" placeholder="Officer remarks">
                                    <button type="submit" class="btn btn-sm btn-success w-100">Confirm Decision</button>
                                </form>
                                <?php elseif ($sc['eligibility_status'] === 'Eligible'): ?>
                                    <div class="text-success small mb-1"><i class="bi bi-check-circle me-1"></i><?= e($sc['approver_name'] ?: 'Approved') ?></div>
                                    <?php if (has_perm('donations.create')): ?>
                                    <a href="<?= e(url('pages/donations.php?action=new&donor_id=' . $sc['donor_id'] . '&screening_id=' . $sc['id'])) ?>" class="btn btn-sm btn-blood">Collect Blood</a>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="text-muted"><?= e($sc['approver_name'] ?: 'Pending') ?></span>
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
