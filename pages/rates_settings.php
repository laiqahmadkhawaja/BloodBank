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
            foreach ($compPrices as $compId => $price) {
                db_exec("UPDATE blood_components SET default_price = ? WHERE id = ?", [max(0, (float)$price), (int)$compId], 'di');
            }

            $updates = [
                'screening_simple_rate' => (string)$simpleRate,
                'screening_elisa_rate' => (string)$elisaRate,
                'screening_simple_steps' => json_encode($simpleLines),
                'screening_elisa_steps' => json_encode($elisaLines),
                'transfusion_consent_instructions' => $consentText,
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

<form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_rates_screening">

    <div class="row g-3">
        <div class="col-lg-6">
            <div class="bbms-card p-4 h-100">
                <h6 class="fw-bold mb-3"><i class="bi bi-cash-coin text-danger me-2"></i>1. Component Base Sale Rates (<?= e(setting('currency_symbol', 'PKR')) ?>)</h6>
                <p class="small text-muted mb-3">Final Sale Price per Bag = <strong>Component Base Rate</strong> + <strong>Screening Method Rate</strong>.</p>
                <div class="table-responsive mb-3">
                    <table class="table table-sm align-middle">
                        <thead><tr><th>Component</th><th>Code</th><th>Shelf Life</th><th style="width:140px;">Base Rate</th></tr></thead>
                        <tbody>
                            <?php foreach ($components as $cp): ?>
                            <tr>
                                <td class="fw-semibold"><?= e($cp['name']) ?></td>
                                <td><code><?= e($cp['short_code']) ?></code></td>
                                <td><?= (int)$cp['default_shelf_life_days'] ?> days</td>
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
                <p class="small text-muted mb-2">Printed on the bottom half of every Blood Issue Report &amp; Consent Form (above Patient Signature).</p>
                <textarea name="transfusion_consent_instructions" rows="6" class="form-control"><?= e($consentText) ?></textarea>
                <div class="mt-3 text-end">
                    <button type="submit" class="btn btn-blood px-4"><i class="bi bi-check2-circle me-1"></i>Save Rates, Steps &amp; Consent Form</button>
                </div>
            </div>
        </div>
    </div>
</form>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
