<?php
require_once __DIR__ . '/simple_ops.php';
$currentPage = basename($_SERVER['PHP_SELF'] ?? '');
$ledgerMode = (string)($_GET['mode'] ?? (isset($_GET['party']) ? 'all' : 'party'));
$lhViewParam = (string)($_GET['view'] ?? (($_GET['status'] ?? '') === 'Due' ? 'due' : 'all'));
$shViewParam = (string)($_GET['view'] ?? (($_GET['status'] ?? '') === 'Due' ? 'due' : 'all'));
$isPatientKhataNav = ($currentPage === 'party_ledger.php' && in_array($ledgerMode, ['patient', 'buyer'], true));
$isPartyKhataNav = ($currentPage === 'party_ledger.php' && !$isPatientKhataNav);
$simpleMode = is_simple_mode();
$sidebarPendingCount = has_perm('inventory.view') ? bbms_get_pending_stock_count() : 0;
$navItem = function (string $file, string $icon, string $label, ?string $perm = null, int $badgeCount = 0) use ($currentPage): string {
    if ($perm !== null && !has_perm($perm)) {
        return '';
    }
    $active = ($currentPage === basename($file)) ? ' active' : '';
    $badge = $badgeCount > 0 ? '<span class="badge bg-warning text-dark ms-auto rounded-pill">' . $badgeCount . '</span>' : '';
    return '<a href="' . e(url('pages/' . $file)) . '" class="bbms-nav-link' . $active . '">'
        . '<i class="bi ' . e($icon) . '"></i><span>' . e($label) . '</span>' . $badge . '</a>';
};
$toggleTarget = $simpleMode ? 'full' : 'simple';
$curScript = basename($_SERVER['PHP_SELF'] ?? 'dashboard.php');
$toggleUrl = url('pages/' . $curScript . '?ui_mode=' . $toggleTarget);
?>
<div class="bbms-sidebar-backdrop" id="bbmsSidebarBackdrop"></div>
<aside class="bbms-sidebar" id="bbmsSidebar" aria-label="Main Navigation">
    <a href="<?= e(url('pages/dashboard.php')) ?>" class="bbms-brand">
        <?php $sidebarLogoUrl = bbms_logo_url(); ?>
        <?php if ($sidebarLogoUrl !== ''): ?>
        <span class="bbms-brand-icon bg-white p-1 overflow-hidden"><img src="<?= e($sidebarLogoUrl) ?>" alt="Logo" style="width:100%;height:100%;object-fit:contain;"></span>
        <?php else: ?>
        <span class="bbms-brand-icon"><i class="bi bi-droplet-fill"></i></span>
        <?php endif; ?>
        <div class="lh-sm overflow-hidden">
            <div class="fw-bold text-truncate" style="font-size:0.95rem;"><?= e(setting('blood_bank_short_name', 'PRBC Blood Bank')) ?></div>
            <small class="text-secondary" style="font-size:0.72rem;"><?= $simpleMode ? 'Easy Blood Bank' : 'Full ERP & Lab' ?></small>
        </div>
    </a>

    <div class="pb-4 flex-grow-1">
        <?php if ($simpleMode): ?>
            <div class="bbms-nav-section">Main Menu</div>
            <?= $navItem('dashboard.php', 'bi-house-heart', 'Home (Main Working)', 'dashboard.view') ?>
            <?= $navItem('quick_issue.php', 'bi-file-earmark-medical', 'Patient Issue & Report', 'issues.view') ?>
            <?= $navItem('direct_donor_issue.php', 'bi-droplet-half', 'Replacement Bleed & Issue', 'issues.view') ?>
            <?= $navItem('separation_only.php', 'bi-layers-half', 'Separation Only', 'inventory.create') ?>
            <?= $navItem('pending_stock.php', 'bi-hourglass-split', 'Pending Stock', 'inventory.view', $sidebarPendingCount) ?>
            <?= $navItem('stock_purchase.php', 'bi-bag-plus', 'Stock In (Bulk Buy)', 'inventory.create') ?>
            <?= $navItem('bulk_sale.php', 'bi-truck', 'Stock Out (Bulk Sale)', 'issues.view') ?>
            <?= $navItem('consumables.php', 'bi-box2-heart', 'Consumable Items', 'inventory.view') ?>
            <?= $navItem('shift_sheet.php', 'bi-file-earmark-richtext', 'Shift Register Sheet', 'reports.view') ?>
            <?= $navItem('quick_donate.php', 'bi-heart-pulse', 'Donor Entry (New Donor)', 'donations.create') ?>
            <?= $navItem('activity_history.php', 'bi-activity', 'Live Activity History', 'issues.view') ?>
            <?= $navItem('inventory.php', 'bi-droplet-half', 'Blood Stock & Expiry', 'inventory.view') ?>
            <?= $navItem('discards.php', 'bi-trash3', 'Discard / Wastage', 'discards.view') ?>
            <?= $navItem('lab_register.php', 'bi-clipboard2-pulse', 'Lab Sheet (لیب رجسٹر)', 'laboratory.view') ?>
            <?php if (has_perm('laboratory.view')): ?>
            <a href="<?= e(url('pages/lab_history.php?view=due')) ?>" class="bbms-nav-link<?= ($currentPage === 'lab_history.php' && $lhViewParam === 'due') ? ' active' : '' ?>">
                <i class="bi bi-exclamation-circle text-warning"></i><span>Due List (لیب بقایا)</span>
            </a>
            <a href="<?= e(url('pages/lab_history.php?view=expenses')) ?>" class="bbms-nav-link<?= ($currentPage === 'lab_history.php' && $lhViewParam === 'expenses') ? ' active' : '' ?>">
                <i class="bi bi-wallet2 text-danger"></i><span>Lab Expense (لیب خرچہ)</span>
            </a>
            <?php endif; ?>
            <?= $navItem('staff_sheet.php', 'bi-journal-check', 'Staff Sheet (اسٹاف شیٹ)', 'dashboard.view') ?>
            <?php if (has_perm('dashboard.view')): ?>
            <a href="<?= e(url('pages/staff_history.php?view=due')) ?>" class="bbms-nav-link<?= ($currentPage === 'staff_history.php' && $shViewParam === 'due') ? ' active' : '' ?>">
                <i class="bi bi-exclamation-circle text-warning"></i><span>Staff Due List (اسٹاف بقایا)</span>
            </a>
            <a href="<?= e(url('pages/staff_history.php?view=expenses')) ?>" class="bbms-nav-link<?= ($currentPage === 'staff_history.php' && $shViewParam === 'expenses') ? ' active' : '' ?>">
                <i class="bi bi-wallet2 text-danger"></i><span>Staff Expense (اسٹاف خرچہ)</span>
            </a>
            <?php endif; ?>
            <?= $navItem('simple_reports.php', 'bi-bar-chart-line', 'Sales & Reports', 'reports.view') ?>
            <?php if (has_perm('reports.view')): ?>
            <a href="<?= e(url('pages/simple_reports.php?tab=due')) ?>" class="bbms-nav-link<?= ($currentPage === 'simple_reports.php' && ($_GET['tab'] ?? '') === 'due') ? ' active' : '' ?>">
                <i class="bi bi-exclamation-circle text-warning"></i><span>Due Payments (Udhar)</span>
            </a>
            <a href="<?= e(url('pages/party_ledger.php?mode=patient')) ?>" class="bbms-nav-link<?= $isPatientKhataNav ? ' active' : '' ?>">
                <i class="bi bi-person-lines-fill"></i><span>Patient Khata (مریض کھاتہ)</span>
            </a>
            <a href="<?= e(url('pages/party_ledger.php?mode=party')) ?>" class="bbms-nav-link<?= $isPartyKhataNav ? ' active' : '' ?>">
                <i class="bi bi-journal-text"></i><span>Party Khata (پارٹی کھاتہ)</span>
            </a>
            <?php endif; ?>
            <?= $navItem('donors.php', 'bi-people', 'Donors List', 'donors.view') ?>
            <?= $navItem('patients.php', 'bi-person-vcard', 'Patients List', 'patients.view') ?>
            <?= $navItem('users.php', 'bi-person-gear', 'Staff & Users', 'users.view') ?>
            <?= $navItem('rates_settings.php', 'bi-sliders', 'Rates & Screening Setup', 'settings.view') ?>
            <?= $navItem('daily_report.php', 'bi-archive', 'Shift Archive & Owner Khata', 'reports.view') ?>
            <?php if (is_super_admin()): ?>
            <?= $navItem('system_update.php', 'bi-cloud-arrow-up', 'System Update', 'settings.edit') ?>
            <?php endif; ?>

            <?php if (can_use_full_mode()): ?>
            <div class="px-3 mt-4">
                <a href="<?= e($toggleUrl) ?>" class="btn btn-sm btn-outline-light w-100 text-start d-flex align-items-center justify-content-between" style="opacity:0.85;">
                    <span><i class="bi bi-grid me-1"></i> Full Lab &amp; Admin</span>
                    <i class="bi bi-chevron-right small"></i>
                </a>
            </div>
            <?php endif; ?>
        <?php else: ?>
            <div class="px-3 pt-3">
                <a href="<?= e($toggleUrl) ?>" class="btn btn-sm btn-light w-100 fw-semibold d-flex align-items-center justify-content-center gap-1">
                    <i class="bi bi-magic"></i> Switch to Simple View
                </a>
            </div>

            <div class="bbms-nav-section">Overview</div>
            <?= $navItem('dashboard.php', 'bi-speedometer2', 'Dashboard', 'dashboard.view') ?>
            <?= $navItem('barcode_scanner.php', 'bi-upc-scan', 'Barcode Scanner', 'inventory.view') ?>
            <?= $navItem('staff_sheet.php', 'bi-journal-check', 'Staff Sheet (اسٹاف شیٹ)', 'dashboard.view') ?>
            <?php if (has_perm('dashboard.view')): ?>
            <a href="<?= e(url('pages/staff_history.php?view=due')) ?>" class="bbms-nav-link<?= ($currentPage === 'staff_history.php' && $shViewParam === 'due') ? ' active' : '' ?>">
                <i class="bi bi-exclamation-circle text-warning"></i><span>Staff Due List (اسٹاف بقایا)</span>
            </a>
            <a href="<?= e(url('pages/staff_history.php?view=expenses')) ?>" class="bbms-nav-link<?= ($currentPage === 'staff_history.php' && $shViewParam === 'expenses') ? ' active' : '' ?>">
                <i class="bi bi-wallet2 text-danger"></i><span>Staff Expense (اسٹاف خرچہ)</span>
            </a>
            <?php endif; ?>

            <?php if (has_any_perm(['donors.view', 'donor_screening.view', 'donations.view', 'emergency_finder.view', 'certificates.view'])): ?>
            <div class="bbms-nav-section">Donor Operations</div>
            <?= $navItem('quick_donate.php', 'bi-lightning-charge', 'Quick Donate (1-Step)', 'donations.create') ?>
            <?= $navItem('donors.php', 'bi-people', 'Donors', 'donors.view') ?>
            <?= $navItem('donor_screening.php', 'bi-clipboard2-pulse', 'Donor Screening', 'donor_screening.view') ?>
            <?= $navItem('donations.php', 'bi-heart-pulse', 'Donations & Collection', 'donations.view') ?>
            <?= $navItem('emergency_finder.php', 'bi-telephone-outbound', 'Emergency Donor Finder', 'emergency_finder.view') ?>
            <?= $navItem('certificates.php', 'bi-award', 'Donor Certificates', 'certificates.view') ?>
            <?php endif; ?>

            <?php if (has_any_perm(['laboratory.view', 'components.view'])): ?>
            <div class="bbms-nav-section">Laboratory</div>
            <?= $navItem('laboratory.php', 'bi-virus', 'Screening & Grouping', 'laboratory.view') ?>
            <?= $navItem('lab_register.php', 'bi-clipboard2-pulse', 'Lab Register & Cash Sheet', 'laboratory.view') ?>
            <?php if (has_perm('laboratory.view')): ?>
            <a href="<?= e(url('pages/lab_history.php?view=due')) ?>" class="bbms-nav-link<?= ($currentPage === 'lab_history.php' && $lhViewParam === 'due') ? ' active' : '' ?>">
                <i class="bi bi-exclamation-circle text-warning"></i><span>Due List (لیب بقایا)</span>
            </a>
            <a href="<?= e(url('pages/lab_history.php?view=expenses')) ?>" class="bbms-nav-link<?= ($currentPage === 'lab_history.php' && $lhViewParam === 'expenses') ? ' active' : '' ?>">
                <i class="bi bi-wallet2 text-danger"></i><span>Lab Expense (لیب خرچہ)</span>
            </a>
            <?php endif; ?>
            <?= $navItem('staff_sheet.php', 'bi-journal-check', 'Staff Sheet (اسٹاف شیٹ)', 'dashboard.view') ?>
            <?php if (has_perm('dashboard.view')): ?>
            <a href="<?= e(url('pages/staff_history.php?view=due')) ?>" class="bbms-nav-link<?= ($currentPage === 'staff_history.php' && $shViewParam === 'due') ? ' active' : '' ?>">
                <i class="bi bi-exclamation-circle text-warning"></i><span>Staff Due List (اسٹاف بقایا)</span>
            </a>
            <a href="<?= e(url('pages/staff_history.php?view=expenses')) ?>" class="bbms-nav-link<?= ($currentPage === 'staff_history.php' && $shViewParam === 'expenses') ? ' active' : '' ?>">
                <i class="bi bi-wallet2 text-danger"></i><span>Staff Expense (اسٹاف خرچہ)</span>
            </a>
            <?php endif; ?>
            <?= $navItem('components.php', 'bi-layers', 'Component Processing', 'components.view') ?>
            <?= $navItem('separation_only.php', 'bi-layers-half', 'Separation Only', 'components.view') ?>
            <?php endif; ?>

            <?php if (has_any_perm(['inventory.view', 'cold_chain.view', 'reservations.view'])): ?>
            <div class="bbms-nav-section">Inventory & Cold Chain</div>
            <?= $navItem('inventory.php', 'bi-box-seam', 'Blood Inventory', 'inventory.view') ?>
            <?= $navItem('pending_stock.php', 'bi-hourglass-split', 'Pending Stock', 'inventory.view', $sidebarPendingCount) ?>
            <?= $navItem('consumables.php', 'bi-box2-heart', 'Consumable Items', 'inventory.view') ?>
            <?= $navItem('storage_locations.php', 'bi-thermometer-snow', 'Storage & Cold Chain', 'cold_chain.view') ?>
            <?= $navItem('reservations.php', 'bi-bookmark-check', 'Reservations', 'reservations.view') ?>
            <?php endif; ?>

            <?php if (has_any_perm(['hospitals.view', 'patients.view', 'requests.view', 'crossmatch.view', 'issues.view'])): ?>
            <div class="bbms-nav-section">Hospital Operations</div>
            <?= $navItem('hospitals.php', 'bi-hospital', 'Hospitals', 'hospitals.view') ?>
            <?= $navItem('patients.php', 'bi-person-vcard', 'Patients', 'patients.view') ?>
            <?= $navItem('requests.php', 'bi-journal-medical', 'Blood Requests', 'requests.view') ?>
            <?= $navItem('crossmatch.php', 'bi-bezier2', 'Cross-Matching', 'crossmatch.view') ?>
            <?= $navItem('issues.php', 'bi-truck', 'Blood Issue / Dispatch', 'issues.view') ?>
            <?= $navItem('quick_issue.php', 'bi-file-earmark-medical', 'Patient Issue & Report', 'issues.view') ?>
            <?= $navItem('direct_donor_issue.php', 'bi-droplet-half', 'Replacement Bleed & Issue', 'issues.view') ?>
            <?= $navItem('bulk_sale.php', 'bi-receipt', 'Bulk Stock Out (Party Sale)', 'issues.view') ?>
            <?php endif; ?>

            <?php if (has_any_perm(['returns.view', 'discards.view', 'quality.view', 'audit.view'])): ?>
            <div class="bbms-nav-section">Quality & Compliance</div>
            <?= $navItem('returns.php', 'bi-arrow-return-left', 'Returns', 'returns.view') ?>
            <?= $navItem('discards.php', 'bi-trash3', 'Discards & Wastage', 'discards.view') ?>
            <?= $navItem('quality.php', 'bi-shield-check', 'Quality, CAPA & Incidents', 'quality.view') ?>
            <?= $navItem('audit_logs.php', 'bi-clock-history', 'Audit Trail', 'audit.view') ?>
            <?php endif; ?>

            <?php if (has_any_perm(['finance.view', 'reports.view', 'notifications.view'])): ?>
            <div class="bbms-nav-section">Finance & Analytics</div>
            <?php if (setting('billing_enabled', true)): ?>
                <?= $navItem('finance.php', 'bi-cash-stack', 'Finance & Billing', 'finance.view') ?>
            <?php endif; ?>
            <?php if (has_perm('reports.view')): ?>
            <a href="<?= e(url('pages/party_ledger.php?mode=patient')) ?>" class="bbms-nav-link<?= $isPatientKhataNav ? ' active' : '' ?>">
                <i class="bi bi-person-lines-fill"></i><span>Patient Khata (مریض کھاتہ)</span>
            </a>
            <a href="<?= e(url('pages/party_ledger.php?mode=party')) ?>" class="bbms-nav-link<?= $isPartyKhataNav ? ' active' : '' ?>">
                <i class="bi bi-journal-text"></i><span>Party Khata (پارٹی کھاتہ)</span>
            </a>
            <?php endif; ?>
            <?= $navItem('notifications.php', 'bi-chat-dots', 'Notifications Log', 'notifications.view') ?>
            <?= $navItem('daily_report.php', 'bi-clipboard2-data', 'Daily Stock Report', 'reports.view') ?>
            <?= $navItem('shift_sheet.php', 'bi-file-earmark-richtext', 'Shift Register Sheet', 'reports.view') ?>
            <?= $navItem('activity_history.php', 'bi-activity', 'Live Activity History', 'issues.view') ?>
            <?= $navItem('reports.php', 'bi-bar-chart-line', 'Reports & Analytics', 'reports.view') ?>
            <?php endif; ?>

            <?php if (has_any_perm(['users.view', 'roles.view', 'settings.view', 'backup.view'])): ?>
            <div class="bbms-nav-section">Administration</div>
            <?= $navItem('users.php', 'bi-person-gear', 'Users & Roles', 'users.view') ?>
            <?= $navItem('settings.php', 'bi-sliders', 'System Settings', 'settings.view') ?>
            <?= $navItem('backup.php', 'bi-database-down', 'Backup & Recovery', 'backup.view') ?>
            <?php if (is_super_admin()): ?>
            <?= $navItem('system_update.php', 'bi-cloud-arrow-up', 'System Update', 'settings.edit') ?>
            <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</aside>
