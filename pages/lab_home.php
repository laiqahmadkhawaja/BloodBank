<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_login();
require_perm('laboratory.view');

$today = date('Y-m-d');
$labTodaySummary = bbms_lab_get_summary($today)['totals'] ?? [];

$page_title = 'Laboratory Workspace (لیب ورک سپیس)';
$page_subtitle = 'لیب رجسٹر، بقایا، ہسٹری اور لیب خرچہ — Separate Lab Interface';
$breadcrumbs = [['label' => 'Laboratory']];
$page_actions = '<button type="button" class="btn btn-sm btn-outline-success fw-semibold" onclick="window.location.reload()"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>';

include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3 mb-3">
    <div class="col-6 col-md-3">
        <a href="<?= e(url('pages/lab_register.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-primary text-center p-3 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-primary-subtle text-primary mb-2" style="width:48px;height:48px;">
                    <i class="bi bi-clipboard2-pulse fs-4"></i>
                </div>
                <div class="fw-bold text-dark">Lab Sheet (لیب رجسٹر)</div>
                <div class="small text-muted mt-1">New Test Entry, Paid/Due &amp; Print Sheet</div>
                <div class="mt-2"><span class="badge bg-primary"><?= (int)($labTodaySummary['entry_count'] ?? 0) ?> Entries Today</span></div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="<?= e(url('pages/lab_history.php?view=due')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-warning text-center p-3 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-warning-subtle text-warning mb-2" style="width:48px;height:48px;">
                    <i class="bi bi-exclamation-circle fs-4"></i>
                </div>
                <div class="fw-bold text-dark">Due List (لیب بقایا)</div>
                <div class="small text-muted mt-1">Receivable &amp; Pending Lab Dues</div>
                <div class="mt-2"><span class="badge bg-warning text-dark"><?= format_money($labTodaySummary['total_lenay_hain'] ?? 0) ?></span></div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="<?= e(url('pages/lab_history.php')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-secondary-subtle text-center p-3 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-light text-dark border mb-2" style="width:48px;height:48px;">
                    <i class="bi bi-clock-history fs-4"></i>
                </div>
                <div class="fw-bold text-dark">Lab History (لیب ہسٹری)</div>
                <div class="small text-muted mt-1">Search Past Slips by Date, Name or Slip #</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="<?= e(url('pages/lab_history.php?view=expenses')) ?>" class="text-decoration-none">
            <div class="bbms-stat-card border-danger-subtle text-center p-3 h-100">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger-subtle text-danger mb-2" style="width:48px;height:48px;">
                    <i class="bi bi-wallet2 fs-4"></i>
                </div>
                <div class="fw-bold text-dark">Lab Expense (لیب خرچہ)</div>
                <div class="small text-muted mt-1">View &amp; Manage Lab Expenses &amp; Shares</div>
                <div class="mt-2"><span class="badge bg-danger-subtle text-danger"><?= format_money($labTodaySummary['expense_paid'] ?? 0) ?></span></div>
            </div>
        </a>
    </div>
</div>

<div class="bbms-card p-3">
    <div class="fw-bold small mb-2"><i class="bi bi-cash-coin text-success me-1"></i>Today's Lab Summary (<?= e(format_date($today)) ?>)</div>
    <div class="row g-2 text-center small">
        <div class="col-6 col-md-3">
            <div class="border rounded p-2 bg-success-subtle bg-opacity-25">
                <div class="text-success" style="font-size:0.75rem;">Cash Received</div>
                <div class="fw-bold fs-6 text-success"><?= format_money($labTodaySummary['cash_received'] ?? 0) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="border rounded p-2 bg-info-subtle bg-opacity-25">
                <div class="text-info-emphasis" style="font-size:0.75rem;">Online Received</div>
                <div class="fw-bold fs-6 text-info-emphasis"><?= format_money($labTodaySummary['online_received'] ?? 0) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="border rounded p-2 bg-primary-subtle bg-opacity-25">
                <div class="text-primary" style="font-size:0.75rem;">Receivable Due (لینے ہیں)</div>
                <div class="fw-bold fs-6 text-primary"><?= format_money($labTodaySummary['total_lenay_hain'] ?? 0) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="border rounded p-2 bg-light border-success">
                <div class="text-success fw-semibold" style="font-size:0.75rem;">Final Lab Cash in Hand</div>
                <div class="fw-bold fs-6 text-dark"><?= format_money($labTodaySummary['final_amount'] ?? 0) ?></div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
