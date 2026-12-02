<?php
require_once __DIR__ . '/../includes/init.php';
require_login();

$user = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $curPass = (string)($_POST['current_password'] ?? '');
    $newPass = (string)($_POST['new_password'] ?? '');
    $confPass = (string)($_POST['confirm_password'] ?? '');

    $row = db_fetch_one("SELECT password_hash FROM users WHERE id = ?", [(int)$user['id']], 'i');
    if (!$row || !password_verify($curPass, $row['password_hash'])) {
        set_flash('danger', 'Current password is incorrect.');
    } elseif (strlen($newPass) < 8 || $newPass !== $confPass) {
        set_flash('danger', 'New password must be at least 8 characters and match confirmation.');
    } else {
        $hash = password_hash($newPass, PASSWORD_DEFAULT);
        db_exec("UPDATE users SET password_hash = ? WHERE id = ?", [$hash, (int)$user['id']], 'si');
        audit_log('PASSWORD_CHANGED', 'users', $user['id'], $user['username']);
        set_flash('success', 'Your password has been updated.');
    }
    redirect('pages/profile.php');
}

$page_title = 'My Profile & Security';
$breadcrumbs = [['label' => 'Profile']];
include __DIR__ . '/../includes/layout_start.php';
?>
<div class="row g-3">
    <div class="col-lg-6">
        <div class="bbms-card p-4">
            <h2 class="h6 fw-bold mb-3">Account Details</h2>
            <dl class="row mb-0 small">
                <dt class="col-sm-4 text-muted">Full Name</dt><dd class="col-sm-8 fw-semibold"><?= e($user['full_name']) ?></dd>
                <dt class="col-sm-4 text-muted">Username</dt><dd class="col-sm-8"><code><?= e($user['username']) ?></code></dd>
                <dt class="col-sm-4 text-muted">Roles</dt><dd class="col-sm-8"><?= e(implode(', ', $user['role_names'])) ?></dd>
                <dt class="col-sm-4 text-muted">Designation</dt><dd class="col-sm-8"><?= e($user['designation'] ?: '—') ?></dd>
                <dt class="col-sm-4 text-muted">Department</dt><dd class="col-sm-8"><?= e($user['department'] ?: '—') ?></dd>
                <dt class="col-sm-4 text-muted">Email</dt><dd class="col-sm-8"><?= e($user['email'] ?: '—') ?></dd>
                <dt class="col-sm-4 text-muted">Last Login</dt><dd class="col-sm-8"><?= format_datetime($user['last_login_at']) ?></dd>
            </dl>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="bbms-card p-4">
            <h2 class="h6 fw-bold mb-3">Change Password</h2>
            <form method="post">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Current Password</label>
                    <input type="password" name="current_password" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">New Password (min 8 characters)</label>
                    <input type="password" name="new_password" class="form-control" minlength="8" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Confirm New Password</label>
                    <input type="password" name="confirm_password" class="form-control" minlength="8" required>
                </div>
                <button type="submit" class="btn btn-blood">Update Password</button>
            </form>
        </div>
    </div>
</div>
<?php include __DIR__ . '/../includes/layout_end.php'; ?>
