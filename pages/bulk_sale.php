<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('issues.view');

bbms_simple_defaults_ensure();
bbms_ensure_issue_donor_overrides_table();
$bloodGroups = get_blood_groups();
$paymentMethods = get_lookups('payment_method');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    require_perm('issues.issue');
    $uid = (int)current_user()['id'];

    if (($_POST['action'] ?? '') === 'quick_add_party') {
        try {
            $hosp = bbms_create_or_update_quick_hospital(
                (string)($_POST['quick_party_name'] ?? ''),
                (string)($_POST['quick_party_phone'] ?? ''),
                $uid
            );
            $verb = !empty($hosp['_created']) ? 'added & selected' : 'already existed — selected';
            set_flash('success', "Hospital / Party '{$hosp['hospital_name']}' ({$hosp['hospital_code']}) {$verb}. Pick bags below to supply.");
            redirect('pages/bulk_sale.php?mode=existing&party=' . urlencode('H:' . (int)$hosp['id']));
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
            redirect('pages/bulk_sale.php?mode=existing&add_party=1');
        }
    }

    $subToken = $_POST['sub_token'] ?? '';
    if (!consume_submission_token('bulk_sale', $subToken)) {
        set_flash('warning', 'Duplicate submission blocked.');
        redirect('pages/bulk_sale.php');
    }

    try {
        $post = $_POST;
        if (($post['patient_mode'] ?? 'bulk_sale') !== 'existing') {
            $post['patient_mode'] = 'bulk_sale';
        }
        $res = bbms_execute_quick_issue($post, $uid, $bloodGroups);
        $dueText = $res['balance'] > 0 ? ' | Due Balance: ' . format_money($res['balance']) : '';
        set_flash('success', "Bulk Stock Out: {$res['qty']} bag(s) issued ({$res['issue_code']})! Stock updated (-{$res['qty']}){$dueText}.");
        $submitAction = $_POST['submit_action'] ?? 'issue_bill';
        if ($submitAction === 'issue_bill') {
            redirect('pages/issue_bill.php?id=' . $res['issue_id']);
        }
        redirect('pages/bulk_sale.php?issued_id=' . $res['issue_id']);
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
        redirect('pages/bulk_sale.php');
    }
}

$formData = bbms_load_issue_form_data();
$availableUnits = $formData['availableUnits'];
$patients = $formData['patients'];
$hospitals = $formData['hospitals'];
$recentIssues = $formData['recentIssues'];

$initMode = (($_GET['mode'] ?? '') === 'new') ? 'bulk_sale' : 'existing';
$preselectUnitIds = array_values(array_unique(array_filter(array_map('intval', array_merge(
    [(int)($_GET['unit_id'] ?? 0)],
    explode(',', (string)($_GET['unit_ids'] ?? ''))
)))));
if (empty($hospitals) && empty($patients)) {
    $initMode = 'bulk_sale';
}
$preselectParty = trim((string)($_GET['party'] ?? ''));
$preselectBg = trim((string)($_GET['blood_group'] ?? ''));
if ($preselectBg !== '' && !in_array($preselectBg, $bloodGroups, true) && $preselectBg !== 'FFP') {
    $preselectBg = '';
}
$openAddParty = !empty($_GET['add_party']);

$page_title = 'Bulk Stock Out / Party Sale (ہسپتال و پارٹی سیل)';
$page_subtitle = 'اسٹاک آؤٹ اور کھاتہ بل — Fast hospital/party supply, multi-bag selection, Khata Due/Paid & Bill Print';
$page_actions = '<a href="' . e(url('pages/quick_issue.php')) . '" class="btn btn-sm btn-outline-danger"><i class="bi bi-file-earmark-medical me-1"></i>Patient Issue &amp; Cross Match Report &rarr;</a>';
$breadcrumbs = [['label' => 'Bulk Stock Out / Party Sale']];
include __DIR__ . '/../includes/layout_start.php';
?>

<?php $justIssuedId = (int)($_GET['issued_id'] ?? 0); ?>
<?php if ($justIssuedId > 0): ?>
<div class="alert alert-success d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div><i class="bi bi-check-circle-fill me-2"></i><strong>Stock Issued Successfully!</strong> Inventory deducted and bill/khata updated.</div>
    <div class="d-flex gap-2">
        <a href="<?= e(url('pages/issue_bill.php?id=' . $justIssuedId)) ?>" class="btn btn-sm btn-dark"><i class="bi bi-receipt me-1"></i>Print Bill</a>
        <a href="<?= e(url('pages/party_ledger.php')) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-journal-text me-1"></i>View Party Khata</a>
    </div>
</div>
<?php endif; ?>

<form method="post" id="quickAddPartyForm" class="d-none">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="quick_add_party">
</form>

<form method="post" id="bulkSaleForm">
    <?= csrf_field() ?>
    <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('bulk_sale')) ?>">

    <div class="row g-3">
        <div class="col-12">
            <!-- 1. HOSPITAL / PARTY SELECTION -->
            <div class="bbms-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                    <label class="form-label fw-bold small mb-0">1. Hospital / Regular Party / Buyer (ہسپتال یا پارٹی)</label>
                    <input type="hidden" name="patient_mode" id="bsExisting" value="existing">
                </div>

                <div id="bsExistingBox" class="<?= $initMode === 'existing' ? '' : 'd-none' ?>">
                    <div id="quickAddPartyBox" class="border border-primary rounded p-2 mb-2 bg-primary-subtle <?= $openAddParty ? '' : 'd-none' ?>">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <div class="small fw-bold text-primary"><i class="bi bi-hospital me-1"></i>Quick Add Hospital / Regular Party</div>
                            <button type="button" class="btn-close btn-sm" id="btnCloseQuickParty" aria-label="Close"></button>
                        </div>
                        <div class="row g-2 align-items-end">
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold mb-1">Hospital / Party Name *</label>
                                <input type="text" form="quickAddPartyForm" name="quick_party_name" id="quickPartyName" class="form-control form-control-sm" placeholder="e.g. City Hospital">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold mb-1">Phone Number</label>
                                <input type="text" form="quickAddPartyForm" name="quick_party_phone" class="form-control form-control-sm" placeholder="0300-1234567">
                            </div>
                            <div class="col-md-3">
                                <button type="submit" form="quickAddPartyForm" class="btn btn-sm btn-primary w-100 fw-semibold">Save &amp; Select</button>
                            </div>
                        </div>
                    </div>

                    <div class="row g-2 align-items-center">
                        <div class="col-lg-6">
                            <div class="d-flex gap-2">
                                <input type="text" class="form-control form-control-sm" style="max-width:190px;" placeholder="Search Party..." data-filter-select="bsPartySel">
                                <select name="existing_patient_id" id="bsPartySel" class="form-select fw-bold border-2 border-dark" style="font-size:1.15rem; min-height:44px; color:#0f172a;">
                                    <option value="">-- Select Hospital / Party --</option>
                                    <option value="__add_new__">+ Add New Hospital / Party (نیا ہسپتال / پارٹی شامل کریں)</option>
                                    <optgroup label="Hospitals / Regular Parties (ہسپتال / پارٹیز)">
                                    <?php foreach ($hospitals as $hp):
                                        if ($hp['hospital_name'] === 'Walk-In / Direct Counter') continue;
                                        $hpDue = (float)($hp['due_balance'] ?? 0);
                                        $hpVal = 'H:' . (int)$hp['id'];
                                        $hpPhone = ($hp['contact_phone'] && $hp['contact_phone'] !== '—' && $hp['contact_phone'] !== '0000-0000000') ? $hp['contact_phone'] : '';
                                    ?>
                                    <option value="<?= e($hpVal) ?>" <?= $preselectParty === $hpVal ? 'selected' : '' ?>
                                            data-due="<?= e(number_format($hpDue, 2, '.', '')) ?>"
                                            data-code="<?= e($hp['hospital_code']) ?>"
                                            data-khata="<?= e(url('pages/party_ledger.php?mode=hospital&key=' . (int)$hp['id'])) ?>">
                                        <?= e($hp['hospital_name']) ?> (Hospital) [<?= e($hp['hospital_code']) ?>]<?= $hpPhone ? ' — ' . e($hpPhone) : '' ?><?= $hpDue > 0 ? ' [Due: PKR ' . number_format($hpDue, 0) . ']' : '' ?>
                                    </option>
                                    <?php endforeach; ?>
                                    </optgroup>
                                    <optgroup label="Individual Parties / Buyers">
                                    <?php foreach ($patients as $pt):
                                        $ptDue = (float)($pt['due_balance'] ?? 0);
                                        $ptKey = bbms_party_key_from_row((string)$pt['full_name'], $pt['contact_phone'] ?? '', (int)($pt['hospital_id'] ?? 0));
                                        $ptVal = 'P:' . (int)$pt['id'];
                                    ?>
                                    <option value="<?= e($ptVal) ?>" <?= $preselectParty === $ptVal ? 'selected' : '' ?>
                                            data-due="<?= e(number_format($ptDue, 2, '.', '')) ?>"
                                            data-code="<?= e($pt['patient_code']) ?>"
                                            data-khata="<?= e(url('pages/party_ledger.php?mode=buyer&key=' . urlencode($ptKey))) ?>">
                                        <?= e($pt['full_name']) ?> [<?= e($pt['patient_code']) ?>]<?= $pt['contact_phone'] ? ' — ' . e($pt['contact_phone']) : '' ?><?= $ptDue > 0 ? ' [Due: PKR ' . number_format($ptDue, 0) . ']' : '' ?>
                                    </option>
                                    <?php endforeach; ?>
                                    </optgroup>
                                </select>
                            </div>
                        </div>
                        <div class="col-lg-6">
                            <div id="bsKhataBanner" class="alert alert-info py-2 px-3 small mb-0 d-none d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <div>
                                    <i class="bi bi-journal-text me-1"></i>
                                    <strong>Khata:</strong> <code id="bsKhataCode"></code> &bull;
                                    <strong>Previous Due:</strong> <span id="bsKhataDue" class="fw-bold text-danger fs-6"></span>
                                </div>
                                <a href="#" id="bsKhataLink" target="_blank" class="btn btn-sm btn-primary py-0 px-2">Open Khata</a>
                            </div>
                        </div>
                    </div>
                </div>

                <div id="bsNewBox" class="row g-2 <?= $initMode === 'bulk_sale' ? '' : 'd-none' ?>">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Buyer / Hospital / Person Name *</label>
                        <input type="text" name="new_patient_name" class="form-control form-control-sm" placeholder="e.g. City Lab / Ahmad">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Phone Number</label>
                        <input type="text" name="new_patient_phone" class="form-control form-control-sm" placeholder="0300-...">
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold mb-1">Hospital Name (Optional)</label>
                        <input type="text" name="custom_hospital_name" class="form-control form-control-sm" placeholder="Type hospital name if applicable">
                    </div>
                    <div class="col-12">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="link_existing_khata" id="bsLinkKhata" value="1" checked>
                            <label class="form-check-label small text-primary fw-semibold" for="bsLinkKhata">
                                Link to existing Khata if same Party/Phone already exists (پرانے کھاتے میں جوڑیں)
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 2. MULTI-BAG STOCK PICKER (GROUPED BY BLOOD GROUP BOXES + DATE-WISE INSIDE EACH BOX) -->
            <?php
            $groupOrder = array_merge($bloodGroups, ['FFP']);
            $bagBuckets = [];
            foreach ($groupOrder as $gk) {
                $bagBuckets[$gk] = [];
            }
            foreach ($availableUnits as $au) {
                $isFfpUnit = (strcasecmp(trim((string)$au['_bg']), 'FFP') === 0 || strcasecmp(trim((string)($au['comp_code'] ?? '')), 'FFP') === 0);
                $bucketKey = $isFfpUnit ? 'FFP' : (string)$au['_bg'];
                if (!isset($bagBuckets[$bucketKey])) {
                    $bagBuckets[$bucketKey] = [];
                }
                $bagBuckets[$bucketKey][] = $au;
            }
            $bagGroupBoxes = [];
            foreach ($bagBuckets as $gKey => $bUnits) {
                if (empty($bUnits)) {
                    continue;
                }
                // Keep strict Date-wise ascending (oldest first) inside each group, preselected first only if same date
                usort($bUnits, function ($a, $b) use ($preselectUnitIds) {
                    $dA = (int)strtotime((string)($a['collection_datetime'] ?? ''));
                    $dB = (int)strtotime((string)($b['collection_datetime'] ?? ''));
                    if ($dA !== $dB) {
                        return $dA <=> $dB;
                    }
                    $aPre = (!empty($preselectUnitIds) && in_array((int)$a['id'], $preselectUnitIds, true)) ? 0 : 1;
                    $bPre = (!empty($preselectUnitIds) && in_array((int)$b['id'], $preselectUnitIds, true)) ? 0 : 1;
                    return ($aPre <=> $bPre) ?: ((int)$a['id'] <=> (int)$b['id']);
                });
                $hasPreInGroup = false;
                $datesArr = [];
                foreach ($bUnits as $buItem) {
                    if (!empty($preselectUnitIds) && in_array((int)$buItem['id'], $preselectUnitIds, true)) {
                        $hasPreInGroup = true;
                    }
                    if (!empty($buItem['collection_datetime'])) {
                        $datesArr[] = format_date($buItem['collection_datetime']);
                    }
                }
                $datesArr = array_values(array_unique($datesArr));
                $dateSpan = empty($datesArr) ? '' : (count($datesArr) === 1 ? $datesArr[0] : ($datesArr[0] . ' → ' . end($datesArr)));
                $bagGroupBoxes[$gKey] = [
                    'key' => $gKey,
                    'units' => $bUnits,
                    'has_pre' => $hasPreInGroup || ($preselectBg === $gKey),
                    'date_span' => $dateSpan,
                ];
            }
            ?>
            <div class="bbms-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <label class="fw-bold small mb-0">2. Pick Blood Bag(s) from Stock (<?= count($availableUnits) ?> Ready)</label>
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1" style="font-size:0.78rem;">
                            Blood Bags Selected: <strong id="bsTopPickedCount">0</strong>
                        </span>
                    </div>
                    <div class="d-flex gap-1 align-items-center flex-wrap">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="bsBtnToggleAll">
                            <i class="bi bi-arrows-expand me-1"></i>Expand All
                        </button>
                        <select id="bsFilterBg" class="form-select form-select-sm" style="width:115px;">
                            <option value="">All Groups</option>
                            <?php foreach ($bloodGroups as $bg): ?><option value="<?= e($bg) ?>" <?= $preselectBg === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option><?php endforeach; ?>
                            <option value="FFP" <?= $preselectBg === 'FFP' ? 'selected' : '' ?>>FFP</option>
                        </select>
                        <input type="text" id="bsFilterTxt" class="form-control form-control-sm" style="width:130px;" placeholder="Bag # / Comp...">
                        <div class="input-group input-group-sm" style="width:135px;" title="Quick-pick top matching bags">
                            <input type="number" id="bsQuickQty" class="form-control" value="2" min="1" max="50">
                            <button type="button" class="btn btn-outline-primary" id="bsBtnPickQty">Pick N</button>
                        </div>
                    </div>
                </div>
                <div id="bsSelectedStrip" class="border border-primary-subtle bg-primary-subtle rounded p-2 mb-2 d-none">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                        <span class="small fw-bold text-primary"><i class="bi bi-check2-square me-1"></i>Selected Bag(s): <span id="bsStripCount">0</span></span>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <div class="input-group input-group-sm" style="width:205px;" title="Apply custom per-bag rate to all currently selected bags">
                                <input type="number" step="1" min="0" id="bsBulkRateInput" class="form-control bg-white" placeholder="Rate / Bag (e.g. 1000)">
                                <button type="button" class="btn btn-primary fw-semibold" id="bsBtnApplyBulkRate">Apply</button>
                            </div>
                            <button type="button" class="btn btn-link btn-sm text-danger p-0 text-decoration-none" id="bsClearSelection" style="font-size:0.75rem;">Clear All</button>
                        </div>
                    </div>
                    <div id="bsSelectedChips" class="d-flex flex-wrap gap-1"></div>
                </div>

                <?php if (empty($bagGroupBoxes)): ?>
                <div class="text-center text-muted py-4 border rounded bg-light-subtle small">No available blood bags in stock.</div>
                <?php else: ?>
                <div id="bsGroupBoxesWrap" class="d-flex flex-column gap-2">
                    <?php $boxLoopIdx = 0; foreach ($bagGroupBoxes as $gKey => $box):
                        $isFfpBox = ($gKey === 'FFP');
                        $isNegBox = (!$isFfpBox && str_ends_with($gKey, '-'));
                        $boxBorder = $isFfpBox ? '#0284c7' : ($isNegBox ? '#dc2626' : '#15803d');
                        $boxBg = $isFfpBox ? '#eff6ff' : ($isNegBox ? '#fef2f2' : '#f0fdf4');
                        $boxSlug = str_replace(['+', '-'], ['_pos', '_neg'], preg_replace('/\s+/', '_', $gKey));
                        $boxBodyId = 'bsGroupBody_' . $boxSlug . '_' . ($boxLoopIdx++);
                        $openInit = !empty($box['has_pre']);
                    ?>
                    <div class="rounded overflow-hidden shadow-sm bs-group-box" data-group-key="<?= e($gKey) ?>" style="border: 2px solid <?= e($boxBorder) ?>; background: #fff;">
                        <div class="p-2 px-3 d-flex justify-content-between align-items-center flex-wrap gap-2 bs-group-header"
                             data-target="<?= e($boxBodyId) ?>"
                             style="background: <?= e($boxBg) ?>; cursor: pointer;">
                            <div class="d-flex align-items-center flex-wrap gap-2">
                                <input type="checkbox" class="form-check-input m-0 bs-group-chk" data-group-key="<?= e($gKey) ?>" title="Select / deselect all bags in <?= e($isFfpBox ? 'FFP' : format_blood_group($gKey)) ?>" onclick="event.stopPropagation();">
                                <?= blood_group_badge($gKey) ?>
                                <span class="badge bg-white text-dark border"><?= count($box['units']) ?> Ready</span>
                                <span class="badge bg-white text-dark border bs-group-sel-badge" data-group-badge="<?= e($gKey) ?>">0 Selected</span>
                                <?php if ($box['date_span'] !== ''): ?>
                                <span class="small text-muted"><i class="bi bi-calendar3 me-1"></i><?= e($box['date_span']) ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="d-flex align-items-center gap-1" onclick="event.stopPropagation();">
                                <button type="button" class="btn btn-sm btn-outline-dark py-0 px-2 bs-group-toggle-btn text-nowrap" data-target="<?= e($boxBodyId) ?>">
                                    <i class="bi <?= $openInit ? 'bi-chevron-up' : 'bi-chevron-down' ?> me-1"></i><?= $openInit ? 'Close' : 'Open' ?>
                                </button>
                            </div>
                        </div>
                        <div id="<?= e($boxBodyId) ?>" class="bs-group-body <?= $openInit ? '' : 'd-none' ?> border-top">
                            <div class="table-responsive" style="max-height: 290px; overflow-y: auto;">
                                <table class="table table-sm table-hover align-middle mb-0 small bs-group-table" data-sortable="1" data-init-sort-col="5" data-init-sort-dir="asc">
                                    <thead class="table-light sticky-top">
                                        <tr>
                                            <th style="width:32px;" data-no-sort="1">Pick</th>
                                            <th>Bag #</th>
                                            <th>Group</th>
                                            <th>Component</th>
                                            <th>Screening</th>
                                            <th>Collected</th>
                                            <th>Expiry</th>
                                            <th class="text-end">Rate</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($box['units'] as $au):
                                            $dispBag = $au['_bag_no'];
                                            $isPreUnit = (!empty($preselectUnitIds) && in_array((int)$au['id'], $preselectUnitIds, true));
                                            $rowBgAttr = $isFfpBox ? 'FFP' : (string)$au['_bg'];
                                        ?>
                                        <tr class="bag-row<?= $isPreUnit ? ' table-primary' : '' ?>"
                                            data-unit-id="<?= (int)$au['id'] ?>"
                                            data-group-key="<?= e($gKey) ?>"
                                            data-bg="<?= e($rowBgAttr) ?>"
                                            data-comp="<?= e($au['comp_code']) ?>"
                                            data-bag="<?= e($dispBag !== '' ? $dispBag : ('Unit #' . (int)$au['id'])) ?>"
                                            data-search="<?= e(strtolower(($dispBag !== '' ? $dispBag : 'no bag') . ' ' . $au['_bg'] . ' ' . format_blood_group($au['_bg']) . ' ' . $au['comp_code'] . ' ' . $au['_method'] . ($isFfpBox ? ' ffp plasma' : ''))) ?>">
                                            <td>
                                                <input type="checkbox" class="form-check-input bag-chk" name="unit_ids[]" value="<?= (int)$au['id'] ?>" data-group-key="<?= e($gKey) ?>" data-price="<?= e($au['_price']) ?>" <?= $isPreUnit ? 'checked' : '' ?>>
                                            </td>
                                            <td><?= $dispBag !== '' ? '<code>' . e($dispBag) . '</code>' : '<span class="text-muted">—</span>' ?></td>
                                            <td><?= blood_group_badge($isFfpBox ? 'FFP' : $au['_bg']) ?><?= ($isFfpBox && strcasecmp((string)$au['_bg'], 'FFP') !== 0) ? ' <span class="text-muted" style="font-size:0.7rem;">(' . e(format_blood_group($au['_bg'])) . ')</span>' : '' ?></td>
                                            <td data-sort-val="<?= e($au['comp_code'] . ' ' . sprintf('%05d', (int)$au['volume_ml'])) ?>"><?= e($au['comp_code']) ?> <span class="text-muted">(<?= (int)$au['volume_ml'] ?>mL)</span></td>
                                            <td><span class="badge bg-light text-dark border"><?= e($au['_method']) ?></span></td>
                                            <td data-sort-val="<?= (int)strtotime((string)($au['collection_datetime'] ?? '')) ?>"><?= !empty($au['collection_datetime']) ? e(format_date($au['collection_datetime'])) : '<span class="text-muted">—</span>' ?></td>
                                            <td data-sort-val="<?= (int)strtotime((string)$au['expiry_date']) ?>"><?= e(format_date($au['expiry_date'])) ?></td>
                                            <td class="text-end" style="width:92px;" data-sort-val="<?= e(number_format((float)$au['_price'], 2, '.', '')) ?>" onclick="event.stopPropagation();">
                                                <input type="number" step="1" min="0"
                                                       name="unit_rate_override[<?= (int)$au['id'] ?>]"
                                                       class="form-control form-control-sm text-end fw-semibold bs-rate-in py-0 px-1"
                                                       style="width:82px; margin-left:auto;"
                                                       value="<?= e(number_format((float)$au['_price'], 0, '.', '')) ?>"
                                                       title="Adjust sale rate for this bag">
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- 3. CROSS MATCH & RECEIVER DETAILS + 4. BILLING & KHATA (SIDE BY SIDE) -->
            <div class="row g-3 mb-3">
                <div class="col-lg-5">
                    <div class="bbms-card p-3 h-100">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                            <span class="fw-bold small">3. Cross Match &amp; Receiver (وصول کنندہ)</span>
                            <div class="btn-group btn-group-sm" role="group">
                                <input type="radio" class="btn-check" name="crossmatch_mode" id="bsXmWithout" value="without" checked>
                                <label class="btn btn-outline-warning text-dark fw-semibold py-0 px-2" for="bsXmWithout">Without CM</label>
                                <input type="radio" class="btn-check" name="crossmatch_mode" id="bsXmCompat" value="compatible">
                                <label class="btn btn-outline-success fw-semibold py-0 px-2" for="bsXmCompat">Compatible</label>
                            </div>
                        </div>
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label small fw-semibold mb-1">Received By</label>
                                <input type="text" name="received_by" class="form-control form-control-sm" placeholder="Receiver name">
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-semibold mb-1">Receiver Phone</label>
                                <input type="text" name="receiver_phone" class="form-control form-control-sm" placeholder="0300-...">
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-semibold mb-1">Remarks / Bill Note</label>
                                <input type="text" name="notes" class="form-control form-control-sm" placeholder="Optional note">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-7">
                    <div class="bbms-card p-3 h-100">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                            <span class="fw-bold small">4. Bulk Sale Bill &amp; Khata (بل اور کھاتہ)</span>
                            <div class="small">
                                Bags: <strong id="bsCount">0</strong> &bull; Sub: <strong id="bsSubtotal">0.00</strong>
                            </div>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6 col-sm-3">
                                <label class="form-label small fw-bold mb-1">Bill Total</label>
                                <input type="number" step="0.01" min="0" name="custom_total_amount" id="bsNet" class="form-control form-control-sm fw-bold text-end" value="0.00">
                            </div>
                            <div class="col-6 col-sm-2">
                                <label class="form-label small mb-1">Discount</label>
                                <input type="number" step="0.01" min="0" name="discount_amount" id="bsDiscount" class="form-control form-control-sm" value="" placeholder="0">
                            </div>
                            <div class="col-6 col-sm-3">
                                <label class="form-label small mb-1">Method</label>
                                <select name="payment_method" id="bsPayMethod" class="form-select form-select-sm">
                                    <?php foreach ($paymentMethods as $pm):
                                        $pmLabel = $pm['item_label'];
                                        $pmText = (strcasecmp($pmLabel, 'Due') === 0) ? 'Due (رقم لینی ہے)' : $pmLabel;
                                    ?><option value="<?= e($pmLabel) ?>"><?= e($pmText) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-sm-2">
                                <label class="form-label small fw-semibold mb-1">Paid</label>
                                <input type="number" step="0.01" min="0" name="paid_amount" id="bsPaid" class="form-control form-control-sm fw-bold" value="0">
                            </div>
                            <div class="col-12 col-sm-2">
                                <label class="form-label small fw-semibold mb-1 text-danger">Due</label>
                                <input type="text" id="bsDue" class="form-control form-control-sm fw-bold text-danger bg-light" value="0.00" readonly>
                            </div>
                        </div>
                        <div class="row g-2">
                            <div class="col-6">
                                <button type="submit" name="submit_action" value="issue_bill" class="btn btn-sm btn-dark w-100 fw-semibold py-2">
                                    <i class="bi bi-receipt me-1"></i>Issue &amp; Print Bill
                                </button>
                            </div>
                            <div class="col-6">
                                <button type="submit" name="submit_action" value="issue_only" class="btn btn-sm btn-blood w-100 fw-semibold py-2">
                                    <i class="bi bi-check2-circle me-1"></i>Issue Stock Only
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12">

            <div class="bbms-card p-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold small"><i class="bi bi-clock-history me-1"></i>Recent Stock Out / Sales</span>
                    <a href="<?= e(url('pages/party_ledger.php')) ?>" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.75rem;">Party Khata</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 small">
                        <thead><tr><th>Issue #</th><th>Party / Hospital</th><th>Bags</th><th>Bill / Due</th><th>Print</th></tr></thead>
                        <tbody>
                            <?php foreach ($recentIssues as $ri): ?>
                            <tr>
                                <td><code><?= e($ri['issue_code']) ?></code><div class="text-muted" style="font-size:0.7rem;"><?= e(format_date($ri['issue_datetime'])) ?></div></td>
                                <td><?= e($ri['patient_name']) ?></td>
                                <td><span class="badge bg-primary-subtle text-primary"><?= (int)$ri['qty'] ?></span></td>
                                <td>
                                    <?= format_money($ri['total_amount'] ?? 0) ?>
                                    <?php if ((float)($ri['balance_amount'] ?? 0) > 0): ?>
                                    <div><span class="badge bg-danger-subtle text-danger">Due: <?= number_format((float)$ri['balance_amount'], 0) ?></span></div>
                                    <?php endif; ?>
                                </td>
                                <td><a href="<?= e(url('pages/issue_bill.php?id=' . (int)$ri['id'])) ?>" class="btn btn-sm btn-outline-dark py-0 px-2"><i class="bi bi-receipt"></i></a></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</form>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const mEx = document.getElementById("bsExisting");
    const mNew = document.getElementById("bsNew");
    const bEx = document.getElementById("bsExistingBox");
    const bNew = document.getElementById("bsNewBox");
    function syncMode() {
        const isEx = mNew ? !mNew.checked : true;
        if (bEx) bEx.classList.toggle("d-none", !isEx);
        if (bNew) bNew.classList.toggle("d-none", isEx);
    }
    if (mEx && mNew) {
        mEx.addEventListener("change", syncMode);
        mNew.addEventListener("change", syncMode);
    }
    syncMode();

    const btnToggle = document.getElementById("btnToggleQuickParty");
    const boxQuick = document.getElementById("quickAddPartyBox");
    const inpQuick = document.getElementById("quickPartyName");
    if (btnToggle && boxQuick) {
        btnToggle.addEventListener("click", function(){
            const open = boxQuick.classList.contains("d-none");
            boxQuick.classList.toggle("d-none");
            if (open && inpQuick) inpQuick.focus();
        });
    }

    const partySel = document.getElementById("bsPartySel");
    const quickBoxEl = document.getElementById("quickAddPartyBox");
    const toggleQuickBtn = document.getElementById("btnToggleQuickParty");
    const closeQuickBtn = document.getElementById("btnCloseQuickParty");
    if (toggleQuickBtn && quickBoxEl) {
        toggleQuickBtn.addEventListener("click", function () {
            const isHidden = quickBoxEl.classList.toggle("d-none");
            if (!isHidden) {
                const qn = document.getElementById("quickPartyName");
                if (qn) qn.focus();
            }
        });
    }
    if (closeQuickBtn && quickBoxEl) {
        closeQuickBtn.addEventListener("click", function () {
            quickBoxEl.classList.add("d-none");
            if (partySel && partySel.value === "__add_new__") partySel.value = "";
        });
    }
    partySel.addEventListener("change", function(){
        if (this.value === "__add_new__") {
            if (quickBoxEl) {
                quickBoxEl.classList.remove("d-none");
                const qn = document.getElementById("quickPartyName");
                if (qn) qn.focus();
            }
            const banner0 = document.getElementById("bsKhataBanner");
            if (banner0) banner0.classList.add("d-none");
            return;
        }
        const opt = this.options[this.selectedIndex];
        const banner = document.getElementById("bsKhataBanner");
        if (banner && opt && opt.value) {
            document.getElementById("bsKhataCode").textContent = opt.getAttribute("data-code") || "";
            const dueVal = parseFloat(opt.getAttribute("data-due") || "0");
            const dueEl = document.getElementById("bsKhataDue");
            dueEl.textContent = "PKR " + dueVal.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
            dueEl.className = dueVal > 0.009 ? "fw-bold text-danger fs-6" : "fw-bold text-success";
            document.getElementById("bsKhataLink").href = opt.getAttribute("data-khata") || "#";
            banner.classList.remove("d-none");
        } else if (banner) {
            banner.classList.add("d-none");
        }
    });
    if (partySel.value) partySel.dispatchEvent(new Event("change"));

    const boxesWrap = document.getElementById("bsGroupBoxesWrap");
    function setBoxOpen(bodyEl, open) {
        if (!bodyEl) return;
        bodyEl.classList.toggle("d-none", !open);
        const box = bodyEl.closest(".bs-group-box");
        const btn = box ? box.querySelector(".bs-group-toggle-btn") : null;
        if (btn) {
            btn.innerHTML = open
                ? "<i class=\"bi bi-chevron-up me-1\"></i>Close"
                : "<i class=\"bi bi-chevron-down me-1\"></i>Open";
        }
    }
    document.querySelectorAll(".bs-group-header, .bs-group-toggle-btn").forEach(function(el){
        el.addEventListener("click", function(e){
            if (e.target && e.target.closest(".bs-group-chk")) return;
            const box = this.closest(".bs-group-box");
            const bodyEl = box ? box.querySelector(".bs-group-body") : null;
            if (bodyEl) setBoxOpen(bodyEl, bodyEl.classList.contains("d-none"));
        });
    });
    const btnToggleAll = document.getElementById("bsBtnToggleAll");
    if (btnToggleAll) {
        let allOpen = false;
        btnToggleAll.addEventListener("click", function(){
            allOpen = !allOpen;
            document.querySelectorAll(".bs-group-body").forEach(function(b){ setBoxOpen(b, allOpen); });
            btnToggleAll.innerHTML = allOpen
                ? "<i class=\"bi bi-arrows-collapse me-1\"></i>Collapse All"
                : "<i class=\"bi bi-arrows-expand me-1\"></i>Expand All";
        });
    }
    document.querySelectorAll(".bs-group-chk").forEach(function(gChk){
        gChk.addEventListener("change", function(){
            const gKey = this.getAttribute("data-group-key");
            const box = this.closest(".bs-group-box");
            if (!box) return;
            box.querySelectorAll("tr.bag-row").forEach(function(tr){
                if (tr.style.display === "none") return;
                const cb = tr.querySelector(".bag-chk");
                if (cb) cb.checked = gChk.checked;
            });
            netEdited = false;
            recalc();
        });
    });

    const bgF = document.getElementById("bsFilterBg");
    const txtF = document.getElementById("bsFilterTxt");
    function filterBags() {
        const bg = bgF.value;
        const q = txtF.value.trim().toLowerCase();
        const isFiltering = (bg !== "" || q !== "");
        document.querySelectorAll(".bs-group-box").forEach(function(box){
            const gKey = box.getAttribute("data-group-key") || "";
            let visibleInBox = 0;
            box.querySelectorAll("tr.bag-row").forEach(function(tr){
                const okBg = !bg || tr.getAttribute("data-bg") === bg || gKey === bg;
                const okTxt = !q || (tr.getAttribute("data-search") || "").indexOf(q) !== -1;
                const show = (okBg && okTxt);
                tr.style.display = show ? "" : "none";
                if (show) visibleInBox++;
            });
            box.classList.toggle("d-none", isFiltering && visibleInBox === 0);
            if (isFiltering && visibleInBox > 0) {
                setBoxOpen(box.querySelector(".bs-group-body"), true);
            }
        });
    }
    bgF.addEventListener("change", filterBags);
    txtF.addEventListener("input", filterBags);
    if (bgF.value) filterBags();

    document.getElementById("bsBtnPickQty").addEventListener("click", function(){
        const n = Math.max(1, parseInt(document.getElementById("bsQuickQty").value || "1", 10));
        let picked = 0;
        document.querySelectorAll(".bs-group-box:not(.d-none) tr.bag-row").forEach(function(tr){
            const cb = tr.querySelector(".bag-chk");
            if (!cb) return;
            if (tr.style.display !== "none" && picked < n) {
                cb.checked = true;
                picked++;
                const box = tr.closest(".bs-group-box");
                if (box) setBoxOpen(box.querySelector(".bs-group-body"), true);
            }
        });
        netEdited = false;
        recalc();
    });

    const discEl = document.getElementById("bsDiscount");
    const netEl = document.getElementById("bsNet");
    const paidEl = document.getElementById("bsPaid");
    const dueEl = document.getElementById("bsDue");
    const payEl = document.getElementById("bsPayMethod");
    let paidEdited = false, netEdited = false;

    const topPickedEl = document.getElementById("bsTopPickedCount");
    const stripEl = document.getElementById("bsSelectedStrip");
    const stripCountEl = document.getElementById("bsStripCount");
    const chipsEl = document.getElementById("bsSelectedChips");
    const clearBtn = document.getElementById("bsClearSelection");
    if (clearBtn) {
        clearBtn.addEventListener("click", function(){
            document.querySelectorAll("#bsGroupBoxesWrap .bag-chk:checked").forEach(function(cb){ cb.checked = false; });
            netEdited = false;
            recalc();
        });
    }
    if (chipsEl) {
        chipsEl.addEventListener("click", function(e){
            const rm = e.target.closest("[data-uncheck-id]");
            if (!rm) return;
            const uid = rm.getAttribute("data-uncheck-id");
            const cb = document.querySelector("#bsGroupBoxesWrap .bag-chk[value=\"" + uid + "\"]");
            if (cb) { cb.checked = false; netEdited = false; recalc(); }
        });
    }

    function makeChip(uid, bg, comp, bag) {
        const badge = document.createElement("span");
        badge.className = "badge bg-white text-dark border border-primary-subtle d-inline-flex align-items-center gap-1 py-1 px-2";
        const bgEl = document.createElement("span");
        const isFfpChip = bg.toUpperCase() === "FFP";
        const isNegChip = bg.endsWith("-") || bg.indexOf("-ve") !== -1;
        bgEl.className = "fw-bold " + (isFfpChip ? "text-primary" : (isNegChip ? "text-danger" : "text-success"));
        bgEl.textContent = bg;
        const compEl = document.createElement("span");
        compEl.textContent = comp;
        const bagEl = document.createElement("code");
        bagEl.className = "text-dark";
        bagEl.textContent = bag;
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "btn-close";
        btn.style.fontSize = "0.55rem";
        btn.setAttribute("data-uncheck-id", uid);
        btn.setAttribute("aria-label", "Remove");
        badge.append(bgEl, compEl, bagEl, btn);
        return badge;
    }

    function getPayableTotal() {
        const bill = Math.max(0, parseFloat(netEl.value || "0"));
        const disc = Math.max(0, parseFloat(discEl.value || "0"));
        return Math.max(0, bill - disc);
    }
    function updateDue() {
        const net = getPayableTotal();
        const paid = Math.max(0, Math.min(net, parseFloat(paidEl.value || "0")));
        dueEl.value = Math.max(0, net - paid).toFixed(2);
    }
    const btnApplyBulkRate = document.getElementById("bsBtnApplyBulkRate");
    const bulkRateIn = document.getElementById("bsBulkRateInput");
    if (btnApplyBulkRate && bulkRateIn) {
        btnApplyBulkRate.addEventListener("click", function(){
            const val = parseFloat(bulkRateIn.value);
            if (isNaN(val) || val < 0) return;
            document.querySelectorAll("#bsGroupBoxesWrap tr.bag-row").forEach(function(tr){
                const cb = tr.querySelector(".bag-chk");
                const rateEl = tr.querySelector(".bs-rate-in");
                if (cb && cb.checked && rateEl) {
                    rateEl.value = val;
                    cb.setAttribute("data-price", val);
                }
            });
            netEdited = false;
            recalc();
        });
    }
    function recalc() {
        let count = 0, sub = 0;
        const groupCounts = {};
        const groupTotals = {};
        const chipsFrag = document.createDocumentFragment();
        document.querySelectorAll("#bsGroupBoxesWrap tr.bag-row").forEach(function(tr){
            const cb = tr.querySelector(".bag-chk");
            if (!cb) return;
            const rateEl = tr.querySelector(".bs-rate-in");
            const rowRate = rateEl ? Math.max(0, parseFloat(rateEl.value || "0")) : parseFloat(cb.getAttribute("data-price") || "0");
            const gKey = tr.getAttribute("data-group-key") || "";
            groupTotals[gKey] = (groupTotals[gKey] || 0) + 1;
            tr.classList.toggle("table-primary", cb.checked);
            if (cb.checked) {
                count++;
                groupCounts[gKey] = (groupCounts[gKey] || 0) + 1;
                sub += rowRate;
                chipsFrag.appendChild(makeChip(
                    tr.getAttribute("data-unit-id") || cb.value,
                    tr.getAttribute("data-bg") || "",
                    tr.getAttribute("data-comp") || "",
                    tr.getAttribute("data-bag") || ""
                ));
            }
        });
        document.querySelectorAll(".bs-group-sel-badge").forEach(function(bEl){
            const gk = bEl.getAttribute("data-group-badge") || "";
            const selC = groupCounts[gk] || 0;
            bEl.textContent = selC + " Selected";
            bEl.className = "badge bs-group-sel-badge " + (selC > 0 ? "bg-primary text-white" : "bg-white text-dark border");
        });
        document.querySelectorAll(".bs-group-chk").forEach(function(gChk){
            const gk = gChk.getAttribute("data-group-key") || "";
            const selC = groupCounts[gk] || 0;
            const totC = groupTotals[gk] || 0;
            gChk.checked = (totC > 0 && selC === totC);
            gChk.indeterminate = (selC > 0 && selC < totC);
        });
        document.getElementById("bsCount").textContent = count;
        if (topPickedEl) topPickedEl.textContent = count;
        if (stripCountEl) stripCountEl.textContent = count;
        if (stripEl) stripEl.classList.toggle("d-none", count === 0);
        if (chipsEl) chipsEl.replaceChildren(chipsFrag);
        document.getElementById("bsSubtotal").textContent = sub.toFixed(2);
        if (!netEdited) netEl.value = sub.toFixed(2);
        const payable = getPayableTotal();
        const isDue = payEl.value.toLowerCase().indexOf("due") !== -1;
        if (isDue) {
            paidEl.value = "0.00";
            paidEl.readOnly = true;
        } else {
            paidEl.readOnly = false;
            if (!paidEdited) paidEl.value = payable.toFixed(2);
        }
        updateDue();
    }
    paidEl.addEventListener("input", function(){ paidEdited = true; updateDue(); });
    function syncPayableFromInputs() {
        const payable = getPayableTotal();
        if (payEl.value.toLowerCase().indexOf("due") !== -1) paidEl.value = "0.00";
        else if (!paidEdited) paidEl.value = payable.toFixed(2);
        updateDue();
    }
    netEl.addEventListener("input", function(){
        netEdited = true;
        syncPayableFromInputs();
    });
    payEl.addEventListener("change", function(){ paidEdited = false; recalc(); });
    discEl.addEventListener("input", syncPayableFromInputs);
    if (boxesWrap) {
        boxesWrap.addEventListener("change", function(e){
            if (e.target.classList.contains("bag-chk")) { netEdited = false; recalc(); }
        });
        boxesWrap.addEventListener("input", function(e){
            if (e.target.classList.contains("bs-rate-in")) {
                const tr = e.target.closest("tr.bag-row");
                const cb = tr ? tr.querySelector(".bag-chk") : null;
                if (cb && cb.checked) {
                    netEdited = false;
                    recalc();
                }
            }
        });
        boxesWrap.addEventListener("click", function(e){
            const tr = e.target.closest("tr.bag-row");
            if (!tr || e.target.tagName === "INPUT" || e.target.closest(".bs-rate-in")) return;
            const cb = tr.querySelector(".bag-chk");
            if (cb) { cb.checked = !cb.checked; netEdited = false; recalc(); }
        });
    }
    if (document.querySelector(".bag-chk:checked")) {
        recalc();
        const firstCheckedRow = document.querySelector(".bag-chk:checked").closest("tr");
        if (firstCheckedRow) firstCheckedRow.scrollIntoView({ block: "nearest" });
    }
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
