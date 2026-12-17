<?php
$user = current_user();
$breadcrumbs = $breadcrumbs ?? [];
$simpleMode = is_simple_mode();
$curPageFile = basename($_SERVER['PHP_SELF'] ?? 'dashboard.php');
$modeSwitchUrl = url('pages/' . $curPageFile . '?ui_mode=' . ($simpleMode ? 'full' : 'simple'));
?>
<div class="bbms-main">
    <header class="bbms-topbar bbms-no-print">
        <div class="d-flex align-items-center gap-2 min-width-0">
            <button type="button" class="btn btn-sm btn-outline-secondary d-lg-none" id="bbmsSidebarToggle" aria-label="Toggle Menu">
                <i class="bi bi-list fs-5"></i>
            </button>
            <nav aria-label="breadcrumb" class="d-none d-sm-block">
                <ol class="breadcrumb mb-0 small">
                    <li class="breadcrumb-item"><a href="<?= e(url('pages/dashboard.php')) ?>" class="text-decoration-none">Home</a></li>
                    <?php foreach ($breadcrumbs as $bc): ?>
                        <?php if (!empty($bc['url'])): ?>
                            <li class="breadcrumb-item"><a href="<?= e($bc['url']) ?>" class="text-decoration-none"><?= e($bc['label']) ?></a></li>
                        <?php else: ?>
                            <li class="breadcrumb-item active" aria-current="page"><?= e($bc['label']) ?></li>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </ol>
            </nav>
        </div>

        <div class="d-flex align-items-center gap-2">
            <?php if (can_use_full_mode()): ?>
            <a href="<?= e($modeSwitchUrl) ?>" class="btn btn-sm <?= $simpleMode ? 'btn-outline-secondary' : 'btn-dark' ?>" title="Switch between Easy Simple View and Full Lab/Admin View">
                <i class="bi <?= $simpleMode ? 'bi-grid' : 'bi-magic' ?> me-1"></i>
                <span class="d-none d-md-inline"><?= $simpleMode ? 'Full Mode' : 'Simple Mode' ?></span>
            </a>
            <?php endif; ?>

            <?php if (!$simpleMode && has_perm('inventory.view')): ?>
            <a href="<?= e(url('pages/barcode_scanner.php')) ?>" class="btn btn-sm btn-outline-dark" title="Scan Barcode / QR">
                <i class="bi bi-upc-scan me-1"></i><span class="d-none d-md-inline">Scan Unit</span>
            </a>
            <?php endif; ?>

            <?php if (has_perm('emergency_finder.view')): ?>
            <a href="<?= e(url('pages/emergency_finder.php')) ?>" class="btn btn-sm btn-blood" title="Find Urgent Blood Donor">
                <i class="bi bi-telephone-outbound me-1"></i><span class="d-none d-sm-inline">Find Donor</span>
            </a>
            <?php endif; ?>

            <div class="dropdown">
                <button class="btn btn-sm btn-light border dropdown-toggle d-flex align-items-center gap-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <i class="bi bi-person-circle text-primary"></i>
                    <span class="d-none d-md-inline"><?= e($user['full_name'] ?? '') ?></span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                    <li class="px-3 py-2 border-bottom">
                        <div class="fw-semibold small"><?= e($user['full_name'] ?? '') ?></div>
                        <div class="text-muted" style="font-size:0.75rem;"><?= e(implode(', ', $user['role_names'] ?? [])) ?></div>
                    </li>
                    <li><a class="dropdown-item small" href="<?= e(url('pages/profile.php')) ?>"><i class="bi bi-key me-2"></i>My Profile & Password</a></li>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <form method="post" action="<?= e(url('logout.php')) ?>" data-no-double-guard="1">
                            <?= csrf_field() ?>
                            <button type="submit" class="dropdown-item small text-danger"><i class="bi bi-box-arrow-right me-2"></i>Sign Out</button>
                        </form>
                    </li>
                </ul>
            </div>
        </div>
    </header>

    <!-- Toast Feedback Container (No Modals) -->
    <div class="bbms-toast-container bbms-no-print" id="bbmsToastContainer">
        <?php foreach (pull_flashes() as $fl): ?>
            <?php
            $tClass = match ($fl['type']) {
                'success' => 'text-bg-success',
                'danger' => 'text-bg-danger',
                'warning' => 'text-bg-warning',
                default => 'text-bg-info',
            };
            ?>
            <div class="toast bbms-toast align-items-center <?= $tClass ?> border-0 mb-2" role="alert" aria-live="assertive" aria-atomic="true">
                <div class="d-flex">
                    <div class="toast-body"><?= e($fl['message']) ?></div>
                    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <main class="bbms-content">
        <div class="d-flex justify-content-between align-items-start align-items-sm-center flex-wrap gap-2 mb-3 bbms-no-print">
            <div>
                <h1 class="h4 fw-bold mb-0"><?= e($page_title ?? 'Dashboard') ?></h1>
                <?php if (!empty($page_subtitle)): ?>
                    <div class="text-muted small"><?= e($page_subtitle) ?></div>
                <?php endif; ?>
            </div>
            <?php if (!empty($page_actions)): ?>
                <div class="d-flex flex-wrap gap-2"><?= $page_actions ?></div>
            <?php endif; ?>
        </div>
