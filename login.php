<?php
require_once __DIR__ . '/includes/init.php';

if (is_logged_in()) {
    redirect('pages/dashboard.php');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $res = attempt_login($username, $password);
    if ($res['ok']) {
        set_flash('success', 'Welcome back, ' . ($res['user']['full_name'] ?? $username) . '.');
        redirect('pages/dashboard.php');
    } else {
        $error = $res['error'] ?? 'Authentication failed.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In — <?= e(setting('blood_bank_short_name', 'PRBC Blood Bank')) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body class="d-flex align-items-center justify-content-center min-vh-100 p-3" style="background: linear-gradient(135deg, #0f1e36 0%, #1d3557 100%);">
<div class="card border-0 shadow-lg" style="max-width: 440px; width: 100%; border-radius: 16px;">
    <div class="card-body p-4 p-sm-5">
        <div class="text-center mb-4">
            <?php $loginLogoUrl = bbms_logo_url(); ?>
            <?php if ($loginLogoUrl !== ''): ?>
            <div class="mb-3"><img src="<?= e($loginLogoUrl) ?>" alt="Logo" style="max-height:64px;max-width:160px;object-fit:contain;"></div>
            <?php else: ?>
            <div class="d-inline-flex align-items-center justify-content-center rounded-3 mb-3" style="width:56px;height:56px;background:#c81e2b;color:#fff;">
                <i class="bi bi-droplet-fill fs-3"></i>
            </div>
            <?php endif; ?>
            <h1 class="h4 fw-bold mb-1"><?= e(setting('blood_bank_short_name', 'PRBC Blood Bank')) ?></h1>
            <p class="text-muted small mb-0"><?= e(setting('blood_bank_name', 'Blood Bank Management System')) ?></p>
        </div>

        <?php foreach (pull_flashes() as $fl): ?>
            <div class="alert alert-<?= e($fl['type']) ?> small py-2"><?= e($fl['message']) ?></div>
        <?php endforeach; ?>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger small py-2"><i class="bi bi-exclamation-triangle me-1"></i><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('login.php')) ?>" autocomplete="off">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label fw-semibold small" for="username">Username</label>
                <div class="input-group">
                    <span class="input-group-text bg-light"><i class="bi bi-person"></i></span>
                    <input type="text" class="form-control" id="username" name="username" required autofocus value="<?= e($_POST['username'] ?? '') ?>" placeholder="Enter your username">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold small" for="password">Password</label>
                <div class="input-group">
                    <span class="input-group-text bg-light"><i class="bi bi-lock"></i></span>
                    <input type="password" class="form-control" id="password" name="password" required placeholder="Enter your password">
                </div>
            </div>
            <div class="d-flex justify-content-between align-items-center mb-3">
                <a href="<?= e(url('password_reset.php')) ?>" class="small text-decoration-none">Forgot / Reset Password?</a>
                <span class="small text-muted"><?= e(setting('license_no', '')) ?></span>
            </div>
            <button type="submit" class="btn btn-blood w-100 py-2 fw-semibold">
                <i class="bi bi-box-arrow-in-right me-1"></i> Sign In
            </button>
        </form>

        <div class="mt-4 pt-3 border-top">
            <div class="small text-muted text-center mb-2">Quick Demo Sign-In (Click a Role)</div>
            <div class="d-flex flex-wrap justify-content-center gap-1">
                <button type="button" class="btn btn-sm btn-outline-dark quick-login-btn" data-user="admin">Admin</button>
                <button type="button" class="btn btn-sm btn-outline-primary quick-login-btn" data-user="reception">Reception</button>
                <button type="button" class="btn btn-sm btn-outline-danger quick-login-btn" data-user="medical">Doctor</button>
                <button type="button" class="btn btn-sm btn-outline-success quick-login-btn" data-user="labtech">Lab</button>
                <button type="button" class="btn btn-sm btn-outline-secondary quick-login-btn" data-user="inventory">Inventory</button>
            </div>
            <div class="text-center text-muted mt-2" style="font-size:0.75rem;">
                Authorized staff portal &bull; <?= e(setting('blood_bank_phone', '')) ?>
            </div>
        </div>
    </div>
</div>
<script src="<?= e(url('assets/vendor/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(url('assets/js/app.js')) ?>"></script>
<script>
document.querySelectorAll('.quick-login-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
        document.getElementById('username').value = btn.getAttribute('data-user');
        document.getElementById('password').value = 'Password@123';
    });
});
</script>
</body>
</html>
