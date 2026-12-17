<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('settings.view');

bbms_simple_defaults_ensure();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    require_perm('settings.edit');
    $action = $_POST['action'] ?? '';

    if ($action === 'save_rates_screening') {
        $simpleRate = max(0, (float)($_POST['screening_simple_rate'] ?? 1500));
        $elisaRate = max(0, (float)($_POST['screening_elisa_rate'] ?? 3000));
        $simpleLines = array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", "", (string)($_POST['screening_simple_steps'] ?? ''))))));
        $elisaLines = array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", "", (string)($_POST['screening_elisa_steps'] ?? ''))))));
        $consentText = trim((string)($_POST['transfusion_consent_instructions'] ?? ''));

        $uid = (int)current_user()['id'];
        db_begin();
        try {
            $compPrices = $_POST['comp_price'] ?? [];
            $compShelves = $_POST['comp_shelf'] ?? [];
            foreach ($compPrices as $compId => $price) {
                $cid = (int)$compId;
                $shelfDays = isset($compShelves[$compId]) ? max(1, min(730, (int)$compShelves[$compId])) : null;
                if ($shelfDays !== null) {
                    db_exec("UPDATE blood_components SET default_price = ?, default_shelf_life_days = ? WHERE id = ?", [max(0, (float)$price), $shelfDays, $cid], 'dii');
                } else {
                    db_exec("UPDATE blood_components SET default_price = ? WHERE id = ?", [max(0, (float)$price), $cid], 'di');
                }
            }

            $bgDisplayFmt = in_array($_POST['blood_group_display_format'] ?? 've', ['ve', 'pos_neg', 'symbol'], true)
                ? $_POST['blood_group_display_format'] : 've';
            $curLogoPath = (string)setting('blood_bank_logo_path', '');
            $newLogoPath = $curLogoPath;
            if (!empty($_FILES['blood_bank_logo']['name']) && (int)($_FILES['blood_bank_logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $newLogoPath = bbms_handle_logo_upload($_FILES['blood_bank_logo'], $curLogoPath);
            } elseif (!empty($_POST['remove_logo'])) {
                bbms_delete_logo_file($curLogoPath);
                $newLogoPath = '';
            }
            $updates = [
                'blood_group_display_format' => $bgDisplayFmt,
                'blood_bank_logo_path' => $newLogoPath,
                'screening_simple_rate' => (string)$simpleRate,
                'screening_elisa_rate' => (string)$elisaRate,
                'screening_simple_steps' => json_encode($simpleLines),
                'screening_elisa_steps' => json_encode($elisaLines),
                'transfusion_consent_instructions' => $consentText,
                'report_center_title' => trim((string)($_POST['report_center_title'] ?? '')),
                'report_center_subtitle' => trim((string)($_POST['report_center_subtitle'] ?? '24/7 Blood Bank Service Provider')),
                'report_title' => trim((string)($_POST['report_title'] ?? 'CROSS MATCH REPORT')),
                'report_compatibility_note' => trim((string)($_POST['report_compatibility_note'] ?? '')),
                'report_signatory_left_name' => trim((string)($_POST['report_signatory_left_name'] ?? '')),
                'report_signatory_left_title' => trim((string)($_POST['report_signatory_left_title'] ?? '')),
                'report_signatory_right_name' => trim((string)($_POST['report_signatory_right_name'] ?? '')),
                'report_signatory_right_title' => trim((string)($_POST['report_signatory_right_title'] ?? '')),
                'report_footer_address' => trim((string)($_POST['report_footer_address'] ?? '')),
            ];
            foreach ($updates as $k => $v) {
                db_exec("UPDATE system_settings SET setting_value = ?, updated_by = ? WHERE setting_key = ?", [$v, $uid, $k], 'sis');
            }
            audit_log('RATES_SCREENING_UPDATED', 'settings', null, 'rates_settings');
            db_commit();
            load_settings(true);
            set_flash('success', 'Rates, automated screening steps, and consent form instructions updated.');
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/rates_settings.php');
    }
}

$components = db_fetch_all("SELECT * FROM blood_components WHERE is_deleted = 0 ORDER BY id ASC");
$methods = bbms_get_screening_methods();
$consentText = (string)setting('transfusion_consent_instructions', '');

$page_title = 'Rates, Screening Steps & Consent Setup';
$page_subtitle = 'ریٹس اور اسکریننگ سیٹنگز — Manage component prices, Simple vs ELISA automated steps, and printable consent text';
$breadcrumbs = [['label' => 'Rates & Screening Setup']];
include __DIR__ . '/../includes/layout_start.php';
?>

<form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_rates_screening">

    <div class="row g-3">
        <div class="col-lg-6">
            <div class="bbms-card p-4 h-100">
                <h6 class="fw-bold mb-3"><i class="bi bi-cash-coin text-danger me-2"></i>1. Component Base Sale Rates &amp; Shelf Life (<?= e(setting('currency_symbol', 'PKR')) ?>)</h6>
                <p class="small text-muted mb-3">Final Sale Price per Bag = <strong>Component Base Rate</strong> + <strong>Screening Rate</strong>. <strong>Shelf Life (Days)</strong> automatically sets new stock Expiry Date (<code>Entry Date + Days</code>).</p>
                <div class="table-responsive mb-3">
                    <table class="table table-sm align-middle">
                        <thead><tr><th>Component</th><th>Code</th><th style="width:110px;">Shelf Life (Days)</th><th style="width:130px;">Base Rate</th></tr></thead>
                        <tbody>
                            <?php foreach ($components as $cp): ?>
                            <tr>
                                <td class="fw-semibold"><?= e($cp['name']) ?></td>
                                <td><code><?= e($cp['short_code']) ?></code></td>
                                <td><input type="number" min="1" max="730" name="comp_shelf[<?= (int)$cp['id'] ?>]" class="form-control form-control-sm" value="<?= (int)$cp['default_shelf_life_days'] ?>"></td>
                                <td><input type="number" step="0.01" min="0" name="comp_price[<?= (int)$cp['id'] ?>]" class="form-control form-control-sm" value="<?= e($cp['default_price']) ?>"></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <h6 class="fw-bold mb-2">Screening Method Surcharge Rates</h6>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Simple Screening Rate</label>
                        <input type="number" step="0.01" min="0" name="screening_simple_rate" class="form-control" value="<?= e($methods['simple']['rate']) ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">ELISA Screening Rate</label>
                        <input type="number" step="0.01" min="0" name="screening_elisa_rate" class="form-control" value="<?= e($methods['elisa']['rate']) ?>">
                    </div>
                    <div class="col-12 mt-2">
                        <label class="form-label small fw-semibold">Blood Group Display Format (بلڈ گروپ لکھائی)</label>
                        <?php $curBgFmt = (string)setting('blood_group_display_format', 've'); ?>
                        <select name="blood_group_display_format" class="form-select form-select-sm">
                            <option value="ve" <?= $curBgFmt === 've' ? 'selected' : '' ?>>A +ve, B +ve, O +ve, AB +ve / A -ve, B -ve...</option>
                            <option value="pos_neg" <?= $curBgFmt === 'pos_neg' ? 'selected' : '' ?>>A Pos, B Pos, O Pos, AB Pos / A Neg, B Neg...</option>
                            <option value="symbol" <?= $curBgFmt === 'symbol' ? 'selected' : '' ?>>A+, B+, O+, AB+ / A-, B-...</option>
                        </select>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="bbms-card p-4 h-100">
                <h6 class="fw-bold mb-3"><i class="bi bi-list-check text-primary me-2"></i>2. Automated Screening Steps (One Step Per Line)</h6>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Simple Screening Steps (Rapid / ICT)</label>
                    <textarea name="screening_simple_steps" rows="5" class="form-control form-control-sm"><?= e(implode("\n", $methods['simple']['steps'])) ?></textarea>
                </div>
                <div>
                    <label class="form-label small fw-semibold">ELISA Screening Steps</label>
                    <textarea name="screening_elisa_steps" rows="5" class="form-control form-control-sm"><?= e(implode("\n", $methods['elisa']['steps'])) ?></textarea>
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="bbms-card p-4">
                <h6 class="fw-bold mb-2"><i class="bi bi-file-earmark-medical text-danger me-2"></i>3. Transfusion Instructions &amp; Patient Consent Form Text</h6>
                <p class="small text-muted mb-2">Printed directly below the compact Cross Match Report card (5-6 lines above Patient Signature).</p>
                <textarea name="transfusion_consent_instructions" rows="5" class="form-control"><?= e($consentText) ?></textarea>
            </div>
        </div>

        <div class="col-12">
            <div class="bbms-card p-4">
                <h6 class="fw-bold mb-3"><i class="bi bi-card-heading text-primary me-2"></i>4. Printable Cross Match Report Card Header, Signatories &amp; Address</h6>
                <div class="row g-2">
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Center / Blood Bank Title</label>
                        <input type="text" name="report_center_title" class="form-control form-control-sm" value="<?= e(setting('report_center_title', '')) ?>" placeholder="Leave blank to use System Settings (<?= e(setting('blood_bank_short_name', setting('blood_bank_name', 'Blood Bank'))) ?>)">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Subtitle</label>
                        <input type="text" name="report_center_subtitle" class="form-control form-control-sm" value="<?= e(setting('report_center_subtitle', '24/7 Blood Bank Service Provider')) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Report Heading</label>
                        <input type="text" name="report_title" class="form-control form-control-sm" value="<?= e(setting('report_title', 'CROSS MATCH REPORT')) ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Compatibility Statement</label>
                        <input type="text" name="report_compatibility_note" class="form-control form-control-sm" value="<?= e(setting('report_compatibility_note', 'ISSUE ONE PINT OF F.W.B AFTER GROUPING AND SCREENING WITH CROSS MATCH COMPATIBLE.')) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Left Signatory Name</label>
                        <input type="text" name="report_signatory_left_name" class="form-control form-control-sm" value="<?= e(setting('report_signatory_left_name', '')) ?>" placeholder="Optional name">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Left Signatory Title</label>
                        <input type="text" name="report_signatory_left_title" class="form-control form-control-sm" value="<?= e(setting('report_signatory_left_title', 'Consultant Biochemist')) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Right Signatory Name</label>
                        <input type="text" name="report_signatory_right_name" class="form-control form-control-sm" value="<?= e(setting('report_signatory_right_name', '')) ?>" placeholder="Optional name">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Right Signatory Title</label>
                        <input type="text" name="report_signatory_right_title" class="form-control form-control-sm" value="<?= e(setting('report_signatory_right_title', 'Consultant Pathologist')) ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Footer Address &amp; Phone Numbers</label>
                        <input type="text" name="report_footer_address" class="form-control form-control-sm" value="<?= e(setting('report_footer_address', '')) ?>" placeholder="Leave blank to use System Settings (<?= e(setting('blood_bank_address', '')) ?>)">
                    </div>
                    <div class="col-12 mt-2 pt-2 border-top">
                        <label class="form-label small fw-semibold"><i class="bi bi-image text-primary me-1"></i>Blood Bank / Report Logo (لوگو اپلوڈ)</label>
                        <?php
                        $curLogoUrl = bbms_logo_url();
                        $rawLogoSetting = trim((string)setting('blood_bank_logo_path', ''));
                        ?>
                        <div class="row g-2 align-items-center">
                            <div class="col-md-6">
                                <input type="file" name="blood_bank_logo" accept="image/png,image/jpeg,image/webp,image/gif" class="form-control form-control-sm">
                                <div class="form-text">PNG, JPG, GIF, or WebP (max 2 MB). Appears on Cross Match Report, Consent Form, Bill, Sidebar &amp; Login.</div>
                                <?php if ($curLogoUrl === '' && $rawLogoSetting !== ''): ?>
                                <div class="alert alert-warning py-1 px-2 small mt-2 mb-0">
                                    <i class="bi bi-exclamation-triangle me-1"></i>Saved logo file (<code><?= e($rawLogoSetting) ?></code>) was not found on this server. Re-upload the logo once above and Save to embed it directly into the database.
                                </div>
                                <?php endif; ?>
                            </div>
                            <?php if ($curLogoUrl !== ''): ?>
                            <div class="col-md-6 d-flex align-items-center gap-3">
                                <div class="border rounded bg-light p-1 d-inline-flex align-items-center justify-content-center" style="width:64px;height:64px;">
                                    <img src="<?= e($curLogoUrl) ?>" alt="Current Logo" style="max-width:54px;max-height:54px;object-fit:contain;">
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="remove_logo" id="chkRemoveLogo" value="1">
                                    <label class="form-check-label small text-danger fw-semibold" for="chkRemoveLogo">Remove current logo</label>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="mt-3 text-end">
                    <button type="submit" class="btn btn-blood px-4"><i class="bi bi-check2-circle me-1"></i>Save Rates, Report Format &amp; Consent Form</button>
                </div>
            </div>
        </div>
    </div>
</form>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
