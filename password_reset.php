<?php
require_once __DIR__ . '/includes/init.php';

if (is_logged_in()) {
    redirect('pages/dashboard.php');
}

$step = 'request';
$tokenPlain = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$msg = '';
$err = '';

if ($tokenPlain !== '') {
    $step = 'reset';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'request_token') {
        $uname = trim((string)($_POST['username'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $user = db_fetch_one("SELECT id, username, email, status FROM users WHERE username = ? AND is_deleted = 0", [$uname]);
        if ($user && $user['status'] === 'active' && strcasecmp((string)$user['email'], $email) === 0) {
            $rawToken = bin2hex(random_bytes(24));
            $tokenHash = hash('sha256', $rawToken);
            $expires = date('Y-m-d H:i:s', time() + 1800);
            db_insert("INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)", [(int)$user['id'], $tokenHash, $expires]);
            audit_log('PASSWORD_RESET_REQUESTED', 'auth', $user['id'], $user['username']);
            // Log notification entry without leaking to public logs in production; display confirmation
            db_insert(
                "INSERT INTO notifications (channel, recipient_name, mobile_number, message_type, message_content, delivery_status, related_type, related_id) VALUES ('System', ?, ?, 'Password Reset', ?, 'Queued', 'user', ?)",
                [$user['username'], $user['email'], 'Password reset token generated (valid 30 min): ' . $rawToken, (int)$user['id']]
            );
            $msg = 'Reset request logged. Contact your Super Admin or check system notifications for your 30-minute reset token.';
        } else {
            $msg = 'If the username and email match an active account, a reset request has been logged.';
        }
    } elseif ($action === 'complete_reset') {
        $newPass = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if (strlen($newPass) < 8 || $newPass !== $confirm) {
            $err = 'Password must be at least 8 characters and match confirmation.';
        } else {
            $hash = hash('sha256', $tokenPlain);
            $rec = db_fetch_one("SELECT * FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at >= NOW() ORDER BY id DESC LIMIT 1", [$hash]);
            if (!$rec) {
                $err = 'Invalid or expired reset token.';
            } else {
                db_begin();
                try {
                    $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                    db_exec("UPDATE users SET password_hash = ?, failed_login_attempts = 0, locked_until = NULL WHERE id = ?", [$newHash, (int)$rec['user_id']], 'si');
                    db_exec("UPDATE password_resets SET used_at = NOW() WHERE id = ?", [(int)$rec['id']], 'i');
                    audit_log('PASSWORD_RESET_COMPLETED', 'auth', $rec['user_id']);
                    db_commit();
                    set_flash('success', 'Password has been reset. You can now sign in.');
                    redirect('login.php');
                } catch (Throwable $e) {
                    db_rollback();
                    $err = 'Unable to reset password.';
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Password Reset — <?= e(setting('blood_bank_short_name', 'PRBC Blood Bank')) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body class="d-flex align-items-center justify-content-center min-vh-100 p-3 bg-light">
<div class="card border-0 shadow-sm" style="max-width:440px;width:100%;border-radius:14px;">
    <div class="card-body p-4">
        <h1 class="h5 fw-bold mb-1">Password Reset</h1>
        <p class="text-muted small mb-3">Verify account details or enter a reset token issued by your administrator.</p>

        <?php if ($msg !== ''): ?><div class="alert alert-info small"><?= e($msg) ?></div><?php endif; ?>
        <?php if ($err !== ''): ?><div class="alert alert-danger small"><?= e($err) ?></div><?php endif; ?>

        <?php if ($step === 'request'): ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="request_token">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Username</label>
                    <input type="text" name="username" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Registered Email</label>
                    <input type="email" name="email" class="form-control" required>
                </div>
                <button type="submit" class="btn btn-blood w-100">Request Reset Token</button>
            </form>
            <hr>
            <form method="get">
                <label class="form-label small fw-semibold">Already have a token?</label>
                <div class="input-group input-group-sm">
                    <input type="text" name="token" class="form-control" placeholder="Paste reset token">
                    <button class="btn btn-outline-secondary" type="submit">Proceed</button>
                </div>
            </form>
        <?php else: ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="complete_reset">
                <input type="hidden" name="token" value="<?= e($tokenPlain) ?>">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">New Password (min 8 chars)</label>
                    <input type="password" name="new_password" class="form-control" minlength="8" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Confirm Password</label>
                    <input type="password" name="confirm_password" class="form-control" minlength="8" required>
                </div>
                <button type="submit" class="btn btn-blood w-100">Update Password</button>
            </form>
        <?php endif; ?>

        <div class="mt-3 text-center">
            <a href="<?= e(url('login.php')) ?>" class="small text-decoration-none">&larr; Back to Sign In</a>
        </div>
    </div>
</div>
</body>
</html>
