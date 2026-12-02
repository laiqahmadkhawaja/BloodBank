<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('notifications.view');

$templates = get_lookups('notification_template');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    require_perm('notifications.create');
    $channel = in_array($_POST['channel'] ?? '', ['SMS', 'WhatsApp', 'System'], true) ? $_POST['channel'] : 'SMS';
    $recName = trim((string)($_POST['recipient_name'] ?? ''));
    $mobile = trim((string)($_POST['mobile_number'] ?? ''));
    $msgType = trim((string)($_POST['message_type'] ?? 'Custom Notice'));
    $content = trim((string)($_POST['message_content'] ?? ''));

    if ($recName !== '' && $content !== '') {
        $status = ($channel === 'SMS' && setting('sms_enabled', false)) ? 'Queued' : 'Simulated';
        $nid = db_insert(
            "INSERT INTO notifications (channel, recipient_name, mobile_number, message_type, message_content, delivery_status, sent_by) VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$channel, $recName, $mobile, $msgType, $content, $status, (int)current_user()['id']]
        );
        audit_log('NOTIFICATION_LOGGED', 'notifications', $nid, $msgType);
        set_flash('success', "Notification logged ({$status}).");
    }
    redirect('pages/notifications.php');
}

$logs = db_fetch_all("SELECT n.*, u.full_name AS sender_name FROM notifications n LEFT JOIN users u ON u.id = n.sent_by ORDER BY n.id DESC LIMIT 60");

$page_title = 'Donor Follow-Up & Notifications Log';
$page_subtitle = 'SMS / WhatsApp / System notification audit log (operates safely with or without live SMS API)';
$breadcrumbs = [['label' => 'Notifications']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <?php if (has_perm('notifications.create')): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Send / Log Notification</h2>
            <form method="post">
                <?= csrf_field() ?>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Channel</label>
                    <select name="channel" class="form-select form-select-sm">
                        <option value="SMS">SMS (<?= setting('sms_enabled', false) ? 'Live Gateway' : 'Offline/Log Mode' ?>)</option>
                        <option value="WhatsApp">WhatsApp</option>
                        <option value="System">System Internal</option>
                    </select>
                </div>
                <div class="mb-2"><label class="form-label small fw-semibold">Recipient Name *</label><input type="text" name="recipient_name" class="form-control form-control-sm" required></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Mobile / Contact</label><input type="text" name="mobile_number" class="form-control form-control-sm" placeholder="0300..."></div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Message Type</label>
                    <select name="message_type" class="form-select form-select-sm">
                        <?php foreach ($templates as $tp): ?><option value="<?= e($tp['item_label']) ?>"><?= e($tp['item_label']) ?></option><?php endforeach; ?>
                        <option value="Custom Notice">Custom Notice</option>
                    </select>
                </div>
                <div class="mb-3"><label class="form-label small fw-semibold">Message Content *</label><textarea name="message_content" class="form-control form-control-sm" rows="3" required></textarea></div>
                <button type="submit" class="btn btn-sm btn-blood w-100">Dispatch / Log Message</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="col-lg-<?= has_perm('notifications.create') ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header"><span>Notification Dispatch History</span></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead><tr><th>Sent At</th><th>Channel</th><th>Recipient</th><th>Type &amp; Content</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php if (empty($logs)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No notifications recorded yet.</td></tr>
                    <?php else: foreach ($logs as $lg): ?>
                        <tr>
                            <td class="text-nowrap"><?= format_datetime($lg['sent_at']) ?></td>
                            <td><span class="badge bg-light text-dark border"><?= e($lg['channel']) ?></span></td>
                            <td><strong><?= e($lg['recipient_name']) ?></strong><div class="text-muted"><?= e($lg['mobile_number']) ?></div></td>
                            <td><strong><?= e($lg['message_type']) ?></strong><div class="text-muted"><?= e($lg['message_content']) ?></div></td>
                            <td><?= status_badge($lg['delivery_status']) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
