<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('emergency_finder.view');

$bloodGroups = get_blood_groups();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    require_perm('emergency_finder.create');
    $donorId = (int)($_POST['donor_id'] ?? 0);
    $reqId = (int)($_POST['request_id'] ?? 0) ?: null;
    $bg = trim((string)($_POST['blood_group'] ?? ''));
    $channel = in_array($_POST['contact_channel'] ?? '', ['Call', 'WhatsApp', 'SMS'], true) ? $_POST['contact_channel'] : 'Call';
    $status = in_array($_POST['contact_status'] ?? '', ['Not Contacted','Contacted','Available','Unavailable','Donated','No Response'], true) ? $_POST['contact_status'] : 'Contacted';
    $notes = trim((string)($_POST['response_notes'] ?? ''));

    $donor = db_fetch_one("SELECT id, donor_code, full_name, mobile, blood_group, contact_permission FROM donors WHERE id = ? AND is_deleted = 0", [$donorId], 'i');
    if ($donor && $donor['contact_permission']) {
        $eclId = db_insert(
            "INSERT INTO emergency_contact_logs (request_id, blood_group, donor_id, contacted_by, contact_channel, contacted_at, contact_status, response_notes)
             VALUES (?, ?, ?, ?, ?, NOW(), ?, ?)",
            [$reqId, ($bg ?: $donor['blood_group']), $donorId, (int)current_user()['id'], $channel, $status, $notes]
        );
        if ($channel === 'SMS' || $channel === 'WhatsApp') {
            $msg = "URGENT: {$donor['blood_group']} blood needed at " . setting('blood_bank_short_name') . " (" . setting('blood_bank_phone') . "). Please contact us if available to donate.";
            db_insert(
                "INSERT INTO notifications (channel, recipient_name, mobile_number, message_type, message_content, delivery_status, related_type, related_id, sent_by)
                 VALUES (?, ?, ?, 'Emergency Donor Request', ?, ?, 'emergency_contact', ?, ?)",
                [$channel, $donor['full_name'], $donor['mobile'], $msg, (setting('sms_enabled', false) ? 'Queued' : 'Simulated'), $eclId, (int)current_user()['id']]
            );
        }
        audit_log('EMERGENCY_DONOR_CONTACTED', 'emergency_finder', $eclId, $donor['donor_code'], null, ['channel' => $channel, 'status' => $status]);
        set_flash('success', "Contact logged for {$donor['donor_code']} ({$status}).");
    } else {
        set_flash('danger', 'Donor not found or has not granted contact permission.');
    }
    redirect('pages/emergency_finder.php?' . http_build_query(array_filter([
        'q' => trim((string)($_POST['filter_q'] ?? '')),
        'blood_group' => $bg,
        'request_id' => $reqId,
    ], fn($v) => $v !== '' && $v !== null && $v !== 0)));
}

$qFilter = trim((string)($_GET['q'] ?? ''));
$bgFilter = trim((string)($_GET['blood_group'] ?? ''));
$includeCompat = isset($_GET['compatible']) && $_GET['compatible'] === '1';
$cityFilter = trim((string)($_GET['city'] ?? ''));
$areaFilter = trim((string)($_GET['area'] ?? ''));
$typeFilter = trim((string)($_GET['donor_type'] ?? ''));
$reqId = (int)($_GET['request_id'] ?? 0);

// Strictly exclude deferred donors, non-consenting donors, and NEVER expose CNIC or medical history!
$where = ["d.is_deleted = 0", "d.status = 'Active'", "d.contact_permission = 1", "(d.next_eligible_date IS NULL OR d.next_eligible_date <= CURDATE())"];
$params = [];

if ($qFilter !== '') {
    $likeQ = '%' . $qFilter . '%';
    $where[] = "(d.full_name LIKE ? OR d.donor_code LIKE ? OR d.mobile LIKE ?)";
    array_push($params, $likeQ, $likeQ, $likeQ);
}

if ($bgFilter !== '') {
    if ($includeCompat) {
        $compat = get_compatible_donor_groups($bgFilter);
        $ph = implode(',', array_fill(0, count($compat), '?'));
        $where[] = "d.blood_group IN ({$ph})";
        $params = array_merge($params, $compat);
    } else {
        $where[] = "d.blood_group = ?";
        $params[] = $bgFilter;
    }
}
if ($cityFilter !== '') {
    $where[] = "d.city LIKE ?";
    $params[] = '%' . $cityFilter . '%';
}
if ($areaFilter !== '') {
    $where[] = "d.area LIKE ?";
    $params[] = '%' . $areaFilter . '%';
}
if ($typeFilter !== '') {
    $where[] = "d.donor_type = ?";
    $params[] = $typeFilter;
}
$whereSql = implode(' AND ', $where);

$candidates = db_fetch_all(
    "SELECT d.id, d.donor_code, d.full_name, d.mobile, d.city, d.area, d.blood_group, d.donor_type, d.last_donation_date, d.total_donations, d.whatsapp_opt_in
     FROM donors d
     WHERE {$whereSql}
     ORDER BY (d.last_donation_date IS NULL) DESC, d.last_donation_date ASC, d.id DESC
     LIMIT 60",
    $params
);

$recentLogs = db_fetch_all(
    "SELECT ecl.*, d.donor_code, d.full_name, u.full_name AS staff_name
     FROM emergency_contact_logs ecl
     INNER JOIN donors d ON d.id = ecl.donor_id
     LEFT JOIN users u ON u.id = ecl.contacted_by
     ORDER BY ecl.id DESC LIMIT 20"
);

$page_title = 'Emergency Donor & Blood Finder';
$page_subtitle = 'Privacy-protected urgent donor search sorted by longest interval since last donation';
$page_actions = has_perm('donations.create')
    ? '<a href="' . e(url('pages/quick_donate.php' . ($bgFilter !== '' ? '?blood_group=' . urlencode($bgFilter) : ''))) . '" class="btn btn-sm btn-blood"><i class="bi bi-person-plus-fill me-1"></i>Add Donor</a>'
    : '';
$breadcrumbs = [['label' => 'Donor Operations'], ['label' => 'Emergency Finder']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="alert alert-light border small mb-3">
    <i class="bi bi-lock text-danger me-1"></i>
    <strong>Privacy Enforcement:</strong> Only active, eligible donors who granted contact permission are listed. CNIC and medical notes are strictly hidden; all contact attempts are audited.
</div>

<div class="bbms-card p-3 mb-3">
    <div class="d-flex flex-wrap gap-1 mb-3 align-items-center">
        <span class="small fw-semibold me-2">Quick Blood Group:</span>
        <a href="<?= e(url('pages/emergency_finder.php')) ?>" class="btn btn-sm <?= ($bgFilter === '' && $qFilter === '' && $cityFilter === '') ? 'btn-dark' : 'btn-outline-secondary' ?>">All</a>
        <?php foreach ($bloodGroups as $bg):
            $pillQs = http_build_query(array_filter(['blood_group' => $bg, 'q' => $qFilter, 'city' => $cityFilter], fn($v) => $v !== ''));
        ?>
        <a href="<?= e(url('pages/emergency_finder.php?' . $pillQs)) ?>"
           class="btn btn-sm <?= $bgFilter === $bg ? 'btn-blood' : 'btn-outline-danger' ?>"><?= e(format_blood_group($bg)) ?></a>
        <?php endforeach; ?>
    </div>
    <datalist id="efCityList">
        <option value="Gujranwala">
        <option value="Wazirabad">
        <option value="Sialkot">
        <option value="Lahore">
        <option value="Islamabad">
        <option value="Rawalpindi">
        <option value="Faisalabad">
    </datalist>
    <form method="get" class="row g-2 align-items-end">
        <input type="hidden" name="request_id" value="<?= $reqId ?>">
        <div class="col-12 col-md-2">
            <label class="form-label small fw-semibold">Donor Name / Phone</label>
            <input type="text" name="q" class="form-control form-control-sm" value="<?= e($qFilter) ?>" placeholder="Search by name, code, phone...">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold">Blood Group</label>
            <select name="blood_group" class="form-select form-select-sm" data-no-search="1">
                <option value="">Any Group</option>
                <?php foreach ($bloodGroups as $bg): ?>
                <option value="<?= e($bg) ?>" <?= $bgFilter === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold">City</label>
            <input type="text" name="city" list="efCityList" class="form-control form-control-sm" value="<?= e($cityFilter) ?>" placeholder="Gujranwala, Lahore...">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold">Area</label>
            <input type="text" name="area" class="form-control form-control-sm" value="<?= e($areaFilter) ?>" placeholder="Area / Town...">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold">Donor Type</label>
            <select name="donor_type" class="form-select form-select-sm" data-no-search="1">
                <option value="">All Types</option>
                <?php foreach (['Voluntary','Replacement','Directed','Grouping Only','Other'] as $dt): ?>
                <option value="<?= $dt ?>" <?= $typeFilter === $dt ? 'selected' : '' ?>><?= $dt ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-md-2 d-flex flex-column gap-1">
            <div class="form-check mb-0">
                <input class="form-check-input" type="checkbox" name="compatible" value="1" id="compatChk" <?= $includeCompat ? 'checked' : '' ?>>
                <label class="form-check-label" for="compatChk" style="font-size:0.75rem;">Compatible Groups</label>
            </div>
            <button type="submit" class="btn btn-sm btn-blood w-100 fw-semibold"><i class="bi bi-search me-1"></i>Find Donors</button>
        </div>
    </form>
</div>

<div class="row g-3">
    <div class="col-12">
        <div class="bbms-card">
            <div class="bbms-card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-people-fill text-danger me-2"></i>Eligible Contactable Donors (<?= count($candidates) ?>)</span>
                <span class="small text-muted fw-normal">Call / WhatsApp &amp; Save Contact Outcome</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light"><tr><th>Donor</th><th>Group</th><th>Location</th><th>Last Donation</th><th>Quick Contact &amp; Save Outcome</th></tr></thead>
                    <tbody>
                    <?php if (empty($candidates)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No matching eligible contactable donors found.</td></tr>
                    <?php else: foreach ($candidates as $cd):
                        $waNum = preg_replace('/\D/', '', $cd['mobile']);
                        if (str_starts_with($waNum, '0')) {
                            $waNum = '92' . substr($waNum, 1);
                        }
                    ?>
                        <tr>
                            <td>
                                <strong><?= e($cd['full_name']) ?></strong>
                                <div class="text-muted"><?= e($cd['donor_code']) ?> &bull; <?= e($cd['donor_type']) ?></div>
                                <div class="fw-semibold text-primary"><?= e($cd['mobile']) ?></div>
                            </td>
                            <td><?= blood_group_badge($cd['blood_group']) ?></td>
                            <td><?= e($cd['city']) ?><?= $cd['area'] ? '<br><span class="text-muted">' . e($cd['area']) . '</span>' : '' ?></td>
                            <td class="text-nowrap"><?= format_date($cd['last_donation_date']) ?><div class="text-muted"><?= (int)$cd['total_donations'] ?> total</div></td>
                            <td>
                                <div class="d-flex flex-wrap gap-1 mb-1">
                                    <a href="tel:<?= e($cd['mobile']) ?>" class="btn btn-sm btn-outline-primary py-0 px-2"><i class="bi bi-telephone me-1"></i>Call</a>
                                    <?php if ($cd['whatsapp_opt_in'] && setting('whatsapp_enabled', true)): ?>
                                    <a href="https://wa.me/<?= e($waNum) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-success py-0 px-2"><i class="bi bi-whatsapp me-1"></i>WhatsApp</a>
                                    <?php endif; ?>
                                </div>
                                <?php if (has_perm('emergency_finder.create')): ?>
                                <form method="post" class="d-flex flex-wrap gap-1 align-items-center">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="donor_id" value="<?= (int)$cd['id'] ?>">
                                    <input type="hidden" name="request_id" value="<?= $reqId ?>">
                                    <input type="hidden" name="filter_q" value="<?= e($qFilter) ?>">
                                    <input type="hidden" name="blood_group" value="<?= e($bgFilter ?: $cd['blood_group']) ?>">
                                    <select name="contact_channel" class="form-select form-select-sm" data-no-search="1" style="width:92px;">
                                        <option value="Call">Call</option>
                                        <option value="WhatsApp">WhatsApp</option>
                                        <option value="SMS">SMS</option>
                                    </select>
                                    <select name="contact_status" class="form-select form-select-sm" data-no-search="1" style="width:118px;">
                                        <option value="Contacted">Contacted</option>
                                        <option value="Available">Available</option>
                                        <option value="Unavailable">Unavailable</option>
                                        <option value="Donated">Donated</option>
                                        <option value="No Response">No Response</option>
                                    </select>
                                    <input type="text" name="response_notes" class="form-control form-control-sm" placeholder="Call notes..." style="width:130px;">
                                    <button type="submit" class="btn btn-sm btn-dark text-nowrap px-2 fw-semibold">Save Log</button>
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

    <div class="col-12">
        <div class="bbms-card">
            <div class="bbms-card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-clock-history text-primary me-2"></i>Recent Emergency Contact Log</span>
                <span class="badge bg-light text-dark border"><?= count($recentLogs) ?> Latest</span>
            </div>
            <div class="p-3">
                <?php if (empty($recentLogs)): ?>
                    <p class="text-muted small mb-0">No outreach logged yet.</p>
                <?php else: ?>
                    <div class="row g-2">
                        <?php foreach ($recentLogs as $rl): ?>
                        <div class="col-12 col-md-6">
                            <div class="border rounded p-2 small bg-light-subtle h-100">
                                <div class="d-flex justify-content-between align-items-center gap-2">
                                    <strong><?= e($rl['donor_code']) ?> &mdash; <?= e($rl['full_name']) ?></strong>
                                    <?= status_badge($rl['contact_status']) ?>
                                </div>
                                <div class="text-muted mt-1"><?= e($rl['contact_channel']) ?> by <?= e($rl['staff_name']) ?> &bull; <?= format_datetime($rl['contacted_at']) ?></div>
                                <?php if ($rl['response_notes']): ?><div class="mt-1"><?= e($rl['response_notes']) ?></div><?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
