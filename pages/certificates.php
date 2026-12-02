<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('certificates.view');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    require_perm('certificates.create');
    $donId = (int)($_POST['donation_id'] ?? 0);
    $signatory = trim((string)($_POST['authorized_signatory'] ?? current_user()['full_name']));

    $don = db_fetch_one("SELECT d.*, dnr.full_name, dnr.mobile, dnr.contact_permission FROM donations d INNER JOIN donors dnr ON dnr.id = d.donor_id WHERE d.id = ? AND d.is_deleted = 0 AND d.status = 'Collected'", [$donId], 'i');
    if (!$don) {
        set_flash('danger', 'Certificates can only be generated for verified Collected donations.');
        redirect('pages/certificates.php');
    }

    $existing = db_fetch_one("SELECT id FROM donor_certificates WHERE donation_id = ?", [$donId], 'i');
    if ($existing) {
        redirect('pages/certificates.php?print=' . $existing['id']);
    }

    db_begin();
    try {
        $certNo = next_document_number('certificate');
        $certId = db_insert(
            "INSERT INTO donor_certificates (certificate_number, donation_id, donor_id, issue_date, issued_by, authorized_signatory) VALUES (?, ?, ?, CURDATE(), ?, ?)",
            [$certNo, $donId, (int)$don['donor_id'], (int)current_user()['id'], $signatory]
        );
        if ($don['contact_permission']) {
            db_insert(
                "INSERT INTO notifications (channel, recipient_name, mobile_number, message_type, message_content, delivery_status, related_type, related_id, sent_by)
                 VALUES ('SMS', ?, ?, 'Certificate Available', ?, ?, 'certificate', ?, ?)",
                [$don['full_name'], $don['mobile'], "Dear {$don['full_name']}, your donor certificate {$certNo} is ready at " . setting('blood_bank_short_name') . ".", (setting('sms_enabled', false) ? 'Queued' : 'Simulated'), $certId, (int)current_user()['id']]
            );
        }
        audit_log('CERTIFICATE_ISSUED', 'certificates', $certId, $certNo, null, ['donation' => $don['donation_code']]);
        db_commit();
        set_flash('success', "Donor Certificate {$certNo} generated.");
        redirect('pages/certificates.php?print=' . $certId);
    } catch (Throwable $e) {
        db_rollback();
        set_flash('danger', 'Failed to generate certificate: ' . $e->getMessage());
        redirect('pages/certificates.php');
    }
}

if (isset($_GET['print'])) {
    $cid = (int)$_GET['print'];
    $cert = db_fetch_one(
        "SELECT dc.*, d.donation_code, d.donation_date, d.donation_type, dnr.donor_code, dnr.full_name, dnr.blood_group, dnr.city
         FROM donor_certificates dc
         INNER JOIN donations d ON d.id = dc.donation_id
         INNER JOIN donors dnr ON dnr.id = dc.donor_id
         WHERE dc.id = ?",
        [$cid], 'i'
    );
    if (!$cert) {
        set_flash('danger', 'Certificate not found.');
        redirect('pages/certificates.php');
    }
    $page_title = 'Donor Certificate: ' . $cert['certificate_number'];
    $breadcrumbs = [['label' => 'Certificates', 'url' => url('pages/certificates.php')], ['label' => $cert['certificate_number']]];
    $page_actions = '<button onclick="window.print()" class="btn btn-sm btn-blood"><i class="bi bi-printer me-1"></i>Print / Save PDF</button>';
    include __DIR__ . '/../includes/layout_start.php';
    ?>
    <div class="bbms-card p-5 mx-auto text-center" style="max-width: 820px; border: 8px double #0f1e36 !important;">
        <div class="mb-3">
            <div class="d-inline-flex align-items-center justify-content-center rounded-circle mb-2" style="width:60px;height:60px;background:#c81e2b;color:#fff;">
                <i class="bi bi-droplet-fill fs-3"></i>
            </div>
            <h2 class="h4 fw-bold text-uppercase mb-0" style="color:#0f1e36;"><?= e(setting('blood_bank_name')) ?></h2>
            <div class="small text-muted"><?= e(setting('blood_bank_address')) ?> &bull; <?= e(setting('blood_bank_phone')) ?></div>
        </div>
        <hr>
        <div class="text-uppercase tracking-wide fw-bold text-danger mb-2" style="letter-spacing:0.15em;">Certificate of Appreciation &amp; Voluntary Blood Donation</div>
        <p class="text-muted mb-1">This certificate is proudly presented to</p>
        <h3 class="display-6 fw-bold my-2" style="color:#0f1e36;"><?= e($cert['full_name']) ?></h3>
        <div class="mb-3">
            <span class="badge bg-dark me-2">Donor ID: <?= e($cert['donor_code']) ?></span>
            <?= blood_group_badge($cert['blood_group']) ?>
        </div>
        <p class="mx-auto mb-4" style="max-width:600px;">
            In grateful recognition of your selfless gift of life through <strong><?= e($cert['donation_type']) ?></strong> donation
            (Reference: <code><?= e($cert['donation_code']) ?></code>) on <strong><?= format_date($cert['donation_date']) ?></strong>.
        </p>

        <div class="row align-items-end pt-4 mt-4 border-top">
            <div class="col-4 text-start small">
                <div><strong>Certificate #:</strong> <?= e($cert['certificate_number']) ?></div>
                <div><strong>Issue Date:</strong> <?= format_date($cert['issue_date']) ?></div>
            </div>
            <div class="col-4 d-flex justify-content-center">
                <div data-qrcode="<?= e($cert['certificate_number'] . '|' . $cert['donor_code'] . '|' . $cert['donation_code']) ?>" data-qr-cell="2"></div>
            </div>
            <div class="col-4 text-end small">
                <div class="fw-bold"><?= e($cert['authorized_signatory']) ?></div>
                <div class="text-muted border-top pt-1 mt-1">Authorized Signatory</div>
            </div>
        </div>
    </div>
    <?php
    include __DIR__ . '/../includes/layout_end.php';
    exit;
}

$verifiedDonations = db_fetch_all(
    "SELECT d.id, d.donation_code, d.donation_date, dnr.donor_code, dnr.full_name, dnr.blood_group, dc.id AS cert_id, dc.certificate_number
     FROM donations d
     INNER JOIN donors dnr ON dnr.id = d.donor_id
     LEFT JOIN donor_certificates dc ON dc.donation_id = d.id
     WHERE d.is_deleted = 0 AND d.status = 'Collected'
     ORDER BY d.id DESC LIMIT 60"
);

$page_title = 'Donor Certificates';
$page_subtitle = 'Generate and print A4 / PDF donor appreciation certificates for verified donations';
$breadcrumbs = [['label' => 'Donor Operations'], ['label' => 'Certificates']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="bbms-card">
    <div class="bbms-card-header"><span>Verified Donations Eligible for Certificates</span></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
            <thead><tr><th>Donation #</th><th>Donor</th><th>Date</th><th>Certificate #</th><th>Action</th></tr></thead>
            <tbody>
            <?php if (empty($verifiedDonations)): ?>
                <tr><td colspan="5" class="text-center text-muted py-4">No verified collected donations yet.</td></tr>
            <?php else: foreach ($verifiedDonations as $vd): ?>
                <tr>
                    <td class="fw-semibold"><?= e($vd['donation_code']) ?></td>
                    <td><?= e($vd['full_name']) ?> (<?= e($vd['donor_code']) ?>) <?= blood_group_badge($vd['blood_group']) ?></td>
                    <td><?= format_date($vd['donation_date']) ?></td>
                    <td><?= $vd['certificate_number'] ? '<code>' . e($vd['certificate_number']) . '</code>' : '<span class="text-muted">Not issued</span>' ?></td>
                    <td>
                        <?php if ($vd['cert_id']): ?>
                            <a href="<?= e(url('pages/certificates.php?print=' . $vd['cert_id'])) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-printer me-1"></i>Print / View</a>
                        <?php elseif (has_perm('certificates.create')): ?>
                            <form method="post" class="d-flex gap-1">
                                <?= csrf_field() ?>
                                <input type="hidden" name="donation_id" value="<?= (int)$vd['id'] ?>">
                                <input type="text" name="authorized_signatory" class="form-control form-control-sm" value="<?= e(current_user()['full_name']) ?>" style="width:160px;">
                                <button type="submit" class="btn btn-sm btn-blood">Generate Certificate</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
